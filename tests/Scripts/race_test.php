<?php

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use App\Models\Product;
use App\Models\User;
use App\Models\Order;

// CONFIG
$productId = 47;
$buyers = 5;
$initialStock = 2;

echo "=== Race Condition Test ===\n\n";

// Reset product
$product = Product::find($productId);
$product->update(['stock_quantity' => $initialStock]);

// Clean up previous test orders
Order::where('order_number', 'like', 'NM-' . now()->format('Ymd') . '%')->delete();

echo "Product: {$product->name}\n";
echo "Stock: {$initialStock}\n";
echo "Buyers: {$buyers}\n\n";

// Get test users
$users = User::where('email', 'like', 'racetest%')->take($buyers)->get();

if ($users->count() < $buyers) {
    echo "ERROR: Not enough test users. Run this in tinker first:\n";
    echo "for (\$i = 0; \$i < 5; \$i++) { User::create(['name' => \"Race Test \$i\", 'email' => \"racetest\$i@example.com\", 'password' => bcrypt('password')]); }\n";
    exit(1);
}

// Fire concurrent requests
$baseUrl = env('APP_URL', 'http://nightmare-mart.test');
$multi = curl_multi_init();
$handles = [];

foreach ($users as $i => $user) {
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => "{$baseUrl}/api/test-checkout-fixed",
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode([
            'user_id' => $user->id,
            'product_id' => $productId,
            'quantity' => 1,
        ]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
    ]);
    curl_multi_add_handle($multi, $ch);
    $handles[$i] = $ch;
}

echo "Firing requests to {$baseUrl}/api/test-checkout...\n";

$running = null;
do {
    curl_multi_exec($multi, $running);
    curl_multi_select($multi);
} while ($running > 0);

// Results
echo "\n=== Results ===\n";
$success = 0;

foreach ($handles as $i => $ch) {
    $response = curl_multi_getcontent($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $result = json_decode($response, true);
    
    if ($httpCode === 0) {
        echo "User {$i}: ⚠ CONNECTION FAILED\n";
    } elseif ($httpCode >= 500) {
        echo "User {$i}: ✗ SERVER ERROR ({$httpCode})\n";
        // Show first 100 chars of error
        echo "         " . substr(strip_tags($response), 0, 100) . "\n";
    } elseif ($result && isset($result['success'])) {
        if ($result['success']) {
            echo "User {$i}: ✓ Order {$result['order_number']}\n";
            $success++;
        } else {
            echo "User {$i}: ✗ {$result['message']}\n";
        }
    } else {
        echo "User {$i}: ⚠ UNEXPECTED (HTTP {$httpCode})\n";
        echo "         " . substr($response, 0, 100) . "\n";
    }
    
    curl_multi_remove_handle($multi, $ch);
    curl_close($ch);
}

curl_multi_close($multi);

// Final state
$product->refresh();

echo "\n=== Final State ===\n";
echo "Stock: {$product->stock_quantity}\n";
echo "Orders created: {$success}\n";

if ($product->stock_quantity < 0) {
    echo "\n🚨 RACE CONDITION! Stock negative by " . abs($product->stock_quantity) . "\n";
} elseif ($success > $initialStock) {
    echo "\n🚨 RACE CONDITION! {$success} orders but only {$initialStock} in stock\n";
} else {
    echo "\n✓ No race condition this run (try again - they're intermittent)\n";
}