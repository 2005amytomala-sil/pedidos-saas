<?php

namespace App\Enums;

enum StockMovementType: string
{
    case Venta = 'venta';
    case Cancelacion = 'cancelacion';
    case Ajuste = 'ajuste';
}
