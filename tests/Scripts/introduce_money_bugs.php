<?php

/**
 * Episode 10: Introduce money bugs via inconsistent rounding
 * 
 * This simulates what happens when different parts of the codebase
 * use different rounding strategies (round vs floor vs ceil).
 */

require __DIR__ . '/../../vendor/autoload.php';

$app = require_once __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;

echo "=== Episode 10: Introducing Money Bugs (Inconsistent Rounding) ===\n\n";

$user = User::first();
$taxRate = 0.08;

$ordersToCreate = 50;
$bugsIntroduced = 0;

for ($i = 0; $i < $ordersToCreate; $i++) {
    $items = [];
    $itemCount = rand(2, 5);
    
    // Build random items
    for ($j = 0; $j < $itemCount; $j++) {
        $product = Product::inRandomOrder()->first();
        $quantity = rand(1, 4);
        $items[] = [
            'product_id' => $product->id,
            'price' => $product->price,
            'quantity' => $quantity,
        ];
    }
    
    // Calculate subtotal (same for both methods)
    $subtotalCents = 0;
    foreach ($items as $item) {
        $subtotalCents += $item['price'] * $item['quantity'];
    }
    
    // BUGGY: Use floor() for tax (simulating inconsistent code)
    $buggyTax = (int) floor($subtotalCents * $taxRate);
    $buggyTotal = $subtotalCents + $buggyTax;
    
    // CORRECT: Use round() for tax
    $correctTax = (int) round($subtotalCents * $taxRate);
    $correctTotal = $subtotalCents + $correctTax;
    
    // Only create order if there's a discrepancy
    $hasBug = ($buggyTotal !== $correctTotal);
    
    if ($hasBug) {
        $bugsIntroduced++;
        $diff = $buggyTotal - $correctTotal;
        
        echo "Order {$bugsIntroduced}: subtotal={$subtotalCents}¢\n";
        echo "  Buggy (floor):   tax={$buggyTax}¢, total={$buggyTotal}¢\n";
        echo "  Correct (round): tax={$correctTax}¢, total={$correctTotal}¢\n";
        echo "  Discrepancy: {$diff}¢\n\n";
        
        // Create order with BUGGY values
        $order = Order::create([
            'user_id' => $user->id,
            'order_number' => Order::generateOrderNumber(),
            'subtotal' => $subtotalCents,
            'tax' => $buggyTax,
            'total' => $buggyTotal,
            'status' => 'completed',
            'placed_at' => now()->subDays(rand(1, 30)),
        ]);
        
        foreach ($items as $item) {
            OrderItem::create([
                'order_id' => $order->id,
                'product_id' => $item['product_id'],
                'quantity' => $item['quantity'],
                'price' => $item['price'],
                'subtotal' => $item['price'] * $item['quantity'],
            ]);
        }
    }
}

echo "=== Summary ===\n";
echo "Orders checked: {$ordersToCreate}\n";
echo "Orders with discrepancies created: {$bugsIntroduced}\n";
echo "\nRun 'php artisan orders:reconcile --limit=50' to see mismatches!\n";