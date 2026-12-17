<?php

declare(strict_types=1);

namespace App\Domains\Finance\Enums;

/**
 * How the money arrived (WF-08: bank deposit or transfer; cash at the
 * counter). No online gateway (A-03/ADR-009) — staff record what the
 * bank evidence shows.
 */
enum PaymentMethod: string
{
    case Cash = 'cash';
    case BankDeposit = 'bank_deposit';
    case BankTransfer = 'bank_transfer';
}
