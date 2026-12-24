<?php

namespace App\Support;

/** Pesos as people read them: 12345.6 is ₱12,345.60. Text only: with `string|int`, PHP turns a float into an int and drops the centavos. */
class Peso
{
    public static function show(string $amount): string
    {
        [$pesos, $cents] = explode('.', bcadd((string) $amount, '0', 2));

        return '₱'.preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $pesos).'.'.$cents;
    }
}
