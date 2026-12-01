/*
 * Línea libre por voz (Punto Venta): entiende lo que se dictó y lo separa en descripción, cantidad, unidad y precio.
 *   LineaVoz.interpretar('disco de embrague 3 unidades a 12 soles')
 *     → { descripcion: 'DISCO DE EMBRAGUE', cantidad: 3, umecod: 'NIU', precio: 12 }
 * "a 12" / "a 12 soles" es el precio de cada uno; "por 36 en total" o "total 36" es el total (se divide entre la cantidad).
 * Sin IA: números en cifras o en palabras ("tres", "doce con cincuenta", "media docena").
 */
(function (global) {
    const UNIDADES = {
        cero: 0, un: 1, uno: 1, una: 1, dos: 2, tres: 3, cuatro: 4, cinco: 5, seis: 6, siete: 7, ocho: 8, nueve: 9, diez: 10,
        once: 11, doce: 12, trece: 13, catorce: 14, quince: 15, dieciseis: 16, diecisiete: 17, dieciocho: 18, diecinueve: 19,
        veinte: 20, veintiun: 21, veintiuno: 21, veintiuna: 21, veintidos: 22, veintitres: 23, veinticuatro: 24, veinticinco: 25,
        veintiseis: 26, veintisiete: 27, veintiocho: 28, veintinueve: 29,
    };
    const DECENAS = { treinta: 30, cuarenta: 40, cincuenta: 50, sesenta: 60, setenta: 70, ochenta: 80, noventa: 90 };
    const CENTENAS = { cien: 100, ciento: 100, doscientos: 200, doscientas: 200, trescientos: 300, trescientas: 300, cuatrocientos: 400,
        cuatrocientas: 400, quinientos: 500, quinientas: 500, seiscientos: 600, seiscientas: 600, setecientos: 700, setecientas: 700,
        ochocientos: 800, ochocientas: 800, novecientos: 900, novecientas: 900 };
    // Unidad dicha → código SUNAT (la docena se cuenta en unidades)
    const MEDIDAS = [
        [/^(unidad|unidades|und|unds|uds|ud|piezas?|pzas?)$/, 'NIU', 1], [/^(kilos?|kilogramos?|kg|kgs)$/, 'KGM', 1],
        [/^(gramos?|gr|grs)$/, 'GRM', 1], [/^(metros?|mts?)$/, 'MTR', 1], [/^(litros?|lts?)$/, 'LTR', 1],
        [/^(galon|galones)$/, 'GLL', 1], [/^(cajas?)$/, 'BX', 1], [/^(pares?)$/, 'PR', 1], [/^(docenas?)$/, 'NIU', 12],
    ];

    const sinTildes = (t) => String(t).toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');

    /** Una o más palabras de número seguidas → su valor ("ciento veinte", "treinta y cinco", "doce con cincuenta") */
    function numeroEnPalabras(tokens, i) {
        let total = 0, usados = 0, alguno = false, parcial = 0;
        while (i + usados < tokens.length) {
            const t = tokens[i + usados];
            if (t === 'mil' && alguno) { total += (parcial || 1) * 1000; parcial = 0; usados++; continue; }
            if (CENTENAS[t] !== undefined) { parcial += CENTENAS[t]; alguno = true; usados++; continue; }
            if (DECENAS[t] !== undefined) { parcial += DECENAS[t]; alguno = true; usados++; continue; }
            if (UNIDADES[t] !== undefined) { parcial += UNIDADES[t]; alguno = true; usados++; continue; }
            // "treinta y cinco": la "y" solo si sigue un número
            if (t === 'y' && alguno && UNIDADES[tokens[i + usados + 1]] !== undefined) { usados++; continue; }
            break;
        }
        return alguno ? { valor: total + parcial, usados } : null;
    }

    /** Pasa los números dichos en palabras a cifras y une "12 con 50" / "12 punto 5" en 12.50 / 12.5 */
    function aCifras(texto) {
        const tokens = sinTildes(texto).replace(/s\/\.?/g, ' soles ').replace(/(\d),(\d)/g, '$1.$2').replace(/[^a-z0-9.ñ\s]/g, ' ').split(/\s+/).filter(Boolean);
        const salida = [];
        for (let i = 0; i < tokens.length; i++) {
            const t = tokens[i];
            if ((t === 'media' || t === 'medio') && /^(docenas?|kilos?|kg|litros?|metros?)$/.test(tokens[i + 1] || '')) { salida.push('0.5'); continue; }
            const n = /^\d+(\.\d+)?$/.test(t) ? { valor: parseFloat(t), usados: 1 } : numeroEnPalabras(tokens, i);
            if (!n) { salida.push(t); continue; }
            let valor = n.valor;
            let j = i + n.usados;
            // Céntimos: "12 con 50", "12 punto 5", "12 soles con 50"
            const conSoles = (tokens[j] === 'soles' || tokens[j] === 'sol') && tokens[j + 1] === 'con';
            if (conSoles) j++;
            if ((tokens[j] === 'con' || tokens[j] === 'punto') && tokens[j + 1]) {
                const c = /^\d+$/.test(tokens[j + 1]) ? { valor: parseInt(tokens[j + 1], 10), usados: 1, texto: tokens[j + 1] } : numeroEnPalabras(tokens, j + 1);
                if (c) {
                    const cifras = c.texto ?? String(c.valor);
                    valor = parseFloat(valor + '.' + (tokens[j] === 'con' && cifras.length === 1 ? '0' + cifras : cifras));
                    j += 1 + c.usados;
                }
            }
            salida.push(String(valor));
            if (conSoles) salida.push('soles');
            i = j - 1;
        }
        return salida;
    }

    function interpretar(texto) {
        const t = aCifras(texto);
        const esNum = (x) => /^\d+(\.\d+)?$/.test(x || '');
        const quitar = new Set();
        let cantidad = null, umecod = 'NIU', precio = null, total = null;

        // Precio: "a 12", "a 12 soles", "12 soles", "por 36 en total", "total 36", "precio 12", "cada uno 12"
        for (let i = 0; i < t.length; i++) {
            if (!esNum(t[i])) continue;
            const antes = t[i - 1], despues = t[i + 1];
            const esTotal = antes === 'total' || (despues === 'en' && t[i + 2] === 'total') || despues === 'total'
                || (despues === 'soles' && t[i + 2] === 'en' && t[i + 3] === 'total');
            if (esTotal || ['a', 'precio', 'cada', 'c/u'].includes(antes) || (antes === 'por' && (despues === 'soles' || despues === 'sol' || i === t.length - 1)) || despues === 'soles' || despues === 'sol') {
                if (esTotal) total = parseFloat(t[i]); else precio = parseFloat(t[i]);
                quitar.add(i);
                for (const k of [i - 1, i + 1, i + 2, i + 3]) {
                    if (['a', 'por', 'precio', 'soles', 'sol', 'en', 'total', 'cada', 'uno', 'una'].includes(t[k])) quitar.add(k);
                }
                break;
            }
        }
        // Cantidad: un número seguido de su unidad ("3 unidades", "2 kilos", "media docena"); si no, el número del inicio
        for (let i = 0; i < t.length && cantidad === null; i++) {
            if (!esNum(t[i]) || quitar.has(i)) continue;
            const medida = MEDIDAS.find(([re]) => re.test(t[i + 1] || ''));
            if (medida) {
                cantidad = parseFloat(t[i]) * medida[2];
                umecod = medida[1];
                quitar.add(i); quitar.add(i + 1);
                if (t[i + 2] === 'de') quitar.add(i + 2);
            }
        }
        if (cantidad === null) {
            const i = t.findIndex((x, k) => esNum(x) && !quitar.has(k));
            // El número del inicio, o el que va justo antes del precio ("pastillas de freno 2 a 45")
            if (i === 0 || (i > 0 && i === t.length - 1) || (i > 0 && quitar.has(i + 1))) { cantidad = parseFloat(t[i]); quitar.add(i); }
        }
        cantidad = cantidad > 0 ? Math.round(cantidad * 1000) / 1000 : 1;
        if (precio === null && total !== null) precio = total / cantidad;
        // Si quedó un número suelto al final sin decir "soles" ("disco de embrague 3 a 12" ya se tomó), es el precio
        if (precio === null) {
            const i = t.length - 1;
            if (esNum(t[i]) && !quitar.has(i)) { precio = parseFloat(t[i]); quitar.add(i); if (t[i - 1] === 'a' || t[i - 1] === 'por') quitar.add(i - 1); }
        }

        const descripcion = t.filter((x, i) => !quitar.has(i)).join(' ')
            .replace(/^(de|del|un|una)\s+/, '').replace(/\s+(de|a|por|en|y)$/, '').trim().toUpperCase();

        return { descripcion, cantidad, umecod, precio: precio !== null ? Math.round(precio * 100) / 100 : 0 };
    }

    global.LineaVoz = { interpretar };
})(typeof window !== 'undefined' ? window : globalThis);
