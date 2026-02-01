<?php

namespace App\Http\Controllers;

use App\Exceptions\InsufficientStockException;
use App\Models\Cart;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Services\CartService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CheckoutController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    /**
     * Show checkout page
     * 
     * Episode 1 BUG: Direct env() usage instead of config()
     * This will break when config:cache is run!
     */
    public function index(CartService $cartService)
    {
        $cart = $cartService->getCart();
        
        if (!$cart || $cart->items->isEmpty()) {
            return redirect()->route('cart.index')
                ->with('error', 'Your cart is empty');
        }

        // ============================================
        // EPISODE 1 BUG: Direct env() call!
        // This returns null after `php artisan config:cache`
        // ============================================
        $taxRate = config('shop.tax_rate');
        
        // Debug logging to help demonstrate the issue
        Log::debug('CheckoutController: Tax rate from env()', [
            'tax_rate' => $taxRate,
            'env_function_result' => env('TAX_RATE'),
            'config_value' => config('shop.tax_rate'),
        ]);
        
        $subtotal = $cart->getSubtotal();
        
        // Episode 10 BUG: Float math for money
        $tax = (int) round($subtotal * $taxRate);
        $total = $subtotal + $tax;

        Log::debug("Checkout page loaded", [
            'user' => Auth::user()->toArray(),
            'cart' => $cart->toArray(),
            'cart_items' => $cart->items->load('product')->toArray(),
            'session' => session()->all(),
        ]);

        return view('checkout.index', [
            'cart' => $cart,
            'subtotal' => $subtotal,
            'tax' => $tax,
            'total' => $total,
            'taxRate' => $taxRate,
        ]);
    }

    /**
     * Process checkout
     * 
     * Episode 4 BUG: Race condition in inventory check
     * No locking, no transaction for inventory updates
     */
    public function store(Request $request, CartService $cartService)
    {
        $cart = $cartService->getCart();
        
        if (!$cart || $cart->items->isEmpty()) {
            return redirect()->route('cart.index')
                ->with('error', 'Your cart is empty');
        }

        // Episode 8 BUG: Excessive logging with sensitive data
        Log::debug('Processing checkout', [
            'user' => Auth::user()->toArray(), // BUG: Logging entire user object
            'cart_items' => $cart->items->toArray(),
            'request' => $request->all(), // BUG: Could include sensitive data
        ]);

        Log::info('Checkout start', [
            'user_id' => Auth::id(),
            'cart_items_count' => $cart->items->count(),
            'subtotal' => $cart->getSubtotal(),
        ]);

        try {
            $order = DB::transaction(function() use ($cart) {
                $orderItems = [];
                $subtotal = 0;

                // phase 1
                foreach ($cart->item as $item) {
                    $product = Product::where('id', $item->product_id)
                        ->lockForUpdate()
                        ->first();

                    if ($product->stock_quantity < $item->quantity) {
                        throw new InsufficientStockException(
                            $product->name,
                            $item->quantity,
                            $product->stock_quantity
                        );
                    }

                    $itemSubtotal = $item->price_at_time * $item->quantity;
                    $subtotal += $itemSubtotal;

                    $orderItems[] = [
                        'product' => $product,
                        'quantity' => $item->quantity,
                        'price' => $item->price_at_time,
                        'subtotal' => $itemSubtotal,
                    ];
                }

                // phase 2 create the order
                $taxRate = config('shop.tax_rate');
                $tax = (int) round($subtotal * $taxRate);

                $order = Order::create([
                    'user_id' => Auth::id(),
                    'order_number' => Order::generateOrderNumber(),
                    'subtotal' => $subtotal,
                    'tax' => $tax,
                    'total' => $subtotal + $tax,
                    'status' => Order::STATUS_PENDING,
                    'placed_at' => now(),
                ]);

                // phase 3
                foreach ($orderItems as $item) {
                    OrderItem::create([
                        'order_id' => $order->id,
                        'product_id' => $item['product']->id,
                        'quantity' => $item['quantity'],
                        'price' => $item['price'],
                        'subtotal' => $item['subtotal'],
                    ]);

                    $item['product']->decrement('stock_quantity', $item['quantity']);
                
                    // Episode 8 BUG: Logging in a loop
                    Log::info("Decreased stock for product {$product->id}", [
                        'product' => $item['product']->name,
                        'quantity_sold' => $item['quantity'],
                        'new_stock' => $item['product']->stock_quantity,
                    ]);
                }

                $cart->items()->delete();
                return $order;
            });

            // Episode 8 BUG: More excessive logging
            Log::info('Order completed', [
                'order' => $order->toArray(),
                'user' => Auth::user()->toArray(),
            ]);

            return redirect()->route('orders.show', $order)
                ->with('success', 'Order placed successfully!');
                
        } catch (InsufficientStockException $e) {
            return back()->with('error', $e->getMessage());
        }
    }
}
