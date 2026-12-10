<?php

namespace App\Enums;

enum PaymentStatus: string
{
    case Pendiente = 'pendiente';
    case Pagado = 'pagado';
    case Reembolsado = 'reembolsado';
}
