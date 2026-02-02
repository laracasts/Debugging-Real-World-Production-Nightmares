<?php

namespace App\Services;

use App\Models\Order;
use App\ValueObjects\Money;
use Illuminate\Support\Facades\Log;

/**
 * Order Calculator Service
 * 
 * Episode 10: The Silent Money Bug
 * 
 * This service demonstrates both the BUGGY and CORRECT ways
 * to calculate order totals. The buggy version uses floating-point
 * math which can cause penny discrepancies.
 */
class OrderCalculator
{
    /**
     * BUGGY VERSION - Uses floor() for tax
     * 
     * This simulates inconsistent rounding that creeps into codebases
     * when different developers (or the same developer on different days)
     * make different choices about how to round.
     */
    public function calculateBuggy(array $items, float $taxRate = 0.08): array
    {

        $subtotalCents = Money::zero();

        foreach ($items as $item) {
            $itemPrice = Money::fromCents($item['price']);
            $itemTotal = $itemPrice->multiply($item['quantity']);
            $subtotalCents = $subtotalCents->add($itemTotal);
        }

        $taxCents = $subtotalCents->percentage(.08);
        $totalCents = $subtotalCents->add($taxCents);


        // $subtotalCents = 0;

        // foreach ($items as $item) {
        //     $subtotalCents += $item['price'] * $item['quantity'];
        // }

        // // BUG: Using floor() instead of round()
        // // This always rounds DOWN, losing up to 1 cent per order
        // $taxCents = (int) floor($subtotalCents * $taxRate);
        
        // $totalCents = $subtotalCents + $taxCents;

        return [
            'subtotal' => $subtotalCents->getCents(),
            'tax' => $taxCents->getCents(),
            'total' => $totalCents->getCents(),
        ];
    }

    /**
     * CORRECT VERSION - Uses round() consistently
     */
    public function calculate(array $items, float $taxRate = 0.08): array
    {
        $subtotalCents = 0;

        foreach ($items as $item) {
            $subtotalCents += $item['price'] * $item['quantity'];
        }

        // CORRECT: Use round() for proper rounding
        $taxCents = (int) round($subtotalCents * $taxRate);
        
        $totalCents = $subtotalCents + $taxCents;

        return [
            'subtotal' => $subtotalCents,
            'tax' => $taxCents,
            'total' => $totalCents,
        ];
    }

    /**
     * Verify an existing order against correct calculation
     */
    public function verifyOrder(Order $order): array
    {
        $items = $order->items->map(function ($item) {
            return [
                'product_id' => $item->product_id,
                'price' => $item->price,
                'quantity' => $item->quantity,
            ];
        })->toArray();

        $taxRate = config('shop.tax_rate', 0.08);
        
        $calculated = $this->calculate($items, $taxRate);
        $calculatedBuggy = $this->calculateBuggy($items, $taxRate);

        return [
            'stored' => [
                'subtotal' => $order->subtotal,
                'tax' => $order->tax,
                'total' => $order->total,
            ],
            'calculated_correct' => $calculated,
            'calculated_buggy' => $calculatedBuggy,
            'matches_correct' => $order->total === $calculated['total'],
            'matches_buggy' => $order->total === $calculatedBuggy['total'],
            'discrepancy' => $order->total - $calculated['total'],
        ];
    }
}
