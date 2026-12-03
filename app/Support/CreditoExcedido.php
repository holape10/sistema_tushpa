<?php

namespace App\Support;

/** El cliente pasó su límite de crédito o tiene deudas vencidas: la caja se lo dice (y el administrador puede vender igual) */
class CreditoExcedido extends \RuntimeException {}
