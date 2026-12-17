<?php

declare(strict_types=1);

namespace Lahatre\Sentinel\Tests\Support;

enum Ability: string
{
    case SaleApprove = 'sale.approve';
    case SaleConfirm = 'sale.confirm';
}
