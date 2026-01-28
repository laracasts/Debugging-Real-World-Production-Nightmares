<?php

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

// Episode 4: Race condition test endpoint (BROKEN version)
Route::post('/test-checkout', function (Request $request) {
    $user = User::find($request->user_id);
    $product = Product::find($request->product_id);
    $quantity = $request->quantity;
    
    // ============================================
    // EPISODE 4 BUG: Race Condition (mirrors CheckoutController@store)
    // ============================================
    if ($product->stock_quantity < $quantity) {
        return response()->json([
            'success' => false,
            'message' => 'Out of stock',
        ]);
    }
    
    // Simulate the processing time your real checkout has
    usleep(rand(10000, 50000));
    
    $taxRate = config('shop.tax_rate', 0.08);
    $subtotal = $product->price * $quantity;
    $tax = (int) round($subtotal * $taxRate);
    $total = $subtotal + $tax;
    
    $order = Order::create([
        'user_id' => $user->id,
        'order_number' => Order::generateOrderNumber(),
        'subtotal' => $subtotal,
        'tax' => $tax,
        'total' => $total,
        'status' => Order::STATUS_PENDING,
        'placed_at' => now(),
    ]);
    
    OrderItem::create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'quantity' => $quantity,
        'price' => $product->price,
        'subtotal' => $subtotal,
    ]);
    
    // ============================================
    // EPISODE 4 BUG: Non-atomic stock decrease
    // ============================================
    $product->stock_quantity -= $quantity;
    $product->save();
    
    return response()->json([
        'success' => true,
        'order_number' => $order->order_number,
    ]);
});

Route::post('/test-checkout-fixed', function (Request $request) {
    $user = User::find($request->user_id);
    $productId = $request->product_id;
    $quantity = $request->quantity;

    try {
        $order = DB::transaction(function () use ($user, $productId, $quantity) {
            $product = Product::where('id', $productId)
                ->lockForUpdate()
                ->first();

                
            if ($product->stock_quantity < $quantity) {
                throw new \App\Exceptions\InsufficientStockException(
                    $product->name,
                    $quantity,
                    $product->stock_quantity
                );
            }

            usleep(rand(10000, 50000)); // Simulate processing

            $taxRate = config('shop.tax_rate', 0.08);
            $subtotal = $product->price * $quantity;
            $tax = (int) round($subtotal * $taxRate);

            $order = Order::create([
                'user_id' => $user->id,
                'order_number' => Order::generateOrderNumber(),
                'subtotal' => $subtotal,
                'tax' => $tax,
                'total' => $subtotal + $tax,
                'status' => Order::STATUS_PENDING,
                'placed_at' => now(),
            ]);

            OrderItem::create([
                'order_id' => $order->id,
                'product_id' => $product->id,
                'quantity' => $quantity,
                'price' => $product->price,
                'subtotal' => $subtotal,
            ]);

            $product->decrement('stock_quantity', $quantity);

            return $order;
        });

        return response()->json([
            'success' => true,
            'order_number' => $order->order_number,
        ]);

    } catch (\App\Exceptions\InsufficientStockException $e) {
        return response()->json([
            'success' => false,
            'message' => 'Out of stock',
        ]);
    } catch (Exception) {
        return response()->json([
            'success' => false,
            'message' => 'cannot obtain lock on record',
        ]);
    }
});