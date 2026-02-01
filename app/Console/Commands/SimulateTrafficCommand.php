<?php

namespace App\Console\Commands;

use App\Models\Product;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

class SimulateTrafficCommand extends Command
{
    protected $signature = 'demo:simulate-traffic {--iterations=500} {--base-url=}';
    protected $description = 'Generate real HTTP traffic to demonstrate log explosion (Episode 8)';

    public function handle()
    {
        $iterations = (int) $this->option('iterations');
        $baseUrl = $this->option('base-url') ?: config('app.url');
        
        $this->info("Sending real HTTP requests to {$baseUrl}");
        $this->warn("Make sure the app is running!");
        $this->newLine();
        
        // Test connectivity first
        try {
            $response = Http::timeout(5)->get("{$baseUrl}/");
            if (!$response->successful()) {
                $this->error("Could not connect to {$baseUrl} - is the server running?");
                return 1;
            }
        } catch (\Exception $e) {
            $this->error("Connection failed: {$e->getMessage()}");
            $this->line("Try: php artisan serve --port=8000");
            $this->line("Or make sure Herd is running.");
            return 1;
        }
        
        $products = Product::take(30)->get();
        $searchTerms = ['shirt', 'jacket', 'pants', 'shoes', 'hat', 'dress', 'coat', 'sweater', 'jeans', 'hoodie'];
        
        if ($products->isEmpty()) {
            $this->error('No products in database. Run seeders first.');
            return 1;
        }
        
        $bar = $this->output->createProgressBar($iterations);
        $startSize = $this->getLogSize();
        $requestCount = 0;
        
        for ($i = 0; $i < $iterations; $i++) {
            try {
                // 1. Search request (~11KB of logs each)
                $term = $searchTerms[array_rand($searchTerms)];
                Http::timeout(10)->get("{$baseUrl}/search", ['q' => $term]);
                $requestCount++;
                
                // 2. Product page view
                $product = $products->random();
                Http::timeout(10)->get("{$baseUrl}/products/{$product->slug}");
                $requestCount++;
                
                // 3. Browse products listing
                Http::timeout(10)->get("{$baseUrl}/products");
                $requestCount++;
                
                // 4. Cart page (every iteration)
                Http::timeout(10)->get("{$baseUrl}/cart");
                $requestCount++;
                
                // 5. Checkout page (every 5th - triggers heavy logging)
                if ($i % 5 === 0) {
                    Http::timeout(10)->get("{$baseUrl}/checkout");
                    $requestCount++;
                }
                
                // 6. Category browsing (every 3rd)
                if ($i % 3 === 0 && $product->category) {
                    Http::timeout(10)->get("{$baseUrl}/categories/{$product->category->slug}");
                    $requestCount++;
                }
                
            } catch (\Exception $e) {
                // Connection errors are fine - we're stress testing
            }
            
            $bar->advance();
        }
        
        $bar->finish();
        $this->newLine(2);
        
        $endSize = $this->getLogSize();
        $growth = $endSize - $startSize;
        
        $this->table(
            ['Metric', 'Value'],
            [
                ['Iterations', number_format($iterations)],
                ['Total HTTP requests', number_format($requestCount)],
                ['Log growth', $this->formatBytes($growth)],
                ['Total log size', $this->formatBytes($endSize)],
                ['Avg per request', $this->formatBytes($requestCount > 0 ? $growth / $requestCount : 0)],
            ]
        );
        
        // Projections based on actual measured growth
        if ($requestCount > 0) {
            $perRequest = $growth / $requestCount;
            $this->newLine();
            $this->warn('📈 Projected growth at production scale:');
            $this->table(
                ['Traffic Level', 'Per Hour', 'Per Day', 'Per Week'],
                [
                    [
                        '1,000 req/hr',
                        $this->formatBytes($perRequest * 1000),
                        $this->formatBytes($perRequest * 24000),
                        $this->formatBytes($perRequest * 168000),
                    ],
                    [
                        '10,000 req/hr',
                        $this->formatBytes($perRequest * 10000),
                        $this->formatBytes($perRequest * 240000),
                        $this->formatBytes($perRequest * 1680000),
                    ],
                    [
                        '50,000 req/hr',
                        $this->formatBytes($perRequest * 50000),
                        $this->formatBytes($perRequest * 1200000),
                        $this->formatBytes($perRequest * 8400000),
                    ],
                ],
            );
        }
        
        return 0;
    }
    
    private function getLogSize(): int
    {
        $logFile = storage_path('logs/laravel.log');
        return file_exists($logFile) ? filesize($logFile) : 0;
    }
    
    private function formatBytes(float $bytes): string
    {
        if ($bytes <= 0) return '0 B';
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = 0;
        while ($bytes >= 1024 && $i < count($units) - 1) {
            $bytes /= 1024;
            $i++;
        }
        return round($bytes, 2) . ' ' . $units[$i];
    }
}