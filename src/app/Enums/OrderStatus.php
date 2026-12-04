<?php

namespace App\Enums;

enum OrderStatus: string
{
    case Recibido = 'recibido';
    case Confirmado = 'confirmado';
    case EnPreparacion = 'en_preparacion';
    case Listo = 'listo';
    case Entregado = 'entregado';
    case Cancelado = 'cancelado';
}
