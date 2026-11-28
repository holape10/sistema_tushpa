<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Todo archivo PHP empieza con "<?php": un espacio o la marca BOM de Windows antes rompe la página entera con
 * "Namespace declaration statement has to be the very first statement" (pasó con ProductoController).
 */
class ArchivosPhpTest extends TestCase
{
    public function test_todos_los_archivos_php_empiezan_con_la_etiqueta_de_php(): void
    {
        $raiz = dirname(__DIR__, 2);
        $malos = [];
        foreach (['app', 'routes', 'config', 'database', 'bootstrap'] as $carpeta) {
            $archivos = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($raiz.'/'.$carpeta, \FilesystemIterator::SKIP_DOTS));
            foreach ($archivos as $archivo) {
                $ruta = str_replace('\\', '/', $archivo->getPathname());
                if ($archivo->getExtension() !== 'php' || str_contains($ruta, '/bootstrap/cache/')) {
                    continue;
                }
                if (file_get_contents($ruta, false, null, 0, 5) !== '<?php') {
                    $malos[] = substr($ruta, strlen($raiz) + 1);
                }
            }
        }

        $this->assertSame([], $malos, 'Quita lo que hay antes de <?php (espacios o BOM)');
    }
}
