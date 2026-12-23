<?php

namespace App\Enums;

enum NegotiationTurn: string
{
    case BUYER = 'BUYER';
    case SUPPLIER = 'SUPPLIER';
    case APPROVER = 'APPROVER';
    case NONE = 'NONE';
}
