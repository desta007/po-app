<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // DomPDF hanya boleh membaca file di dalam chroot (default: base_path()).
        // Di VPS, `storage` adalah symlink ke /var/www/po-app/shared/storage —
        // realpath-nya di luar rilis, sehingga logo & foto produk diblokir.
        // Tambahkan realpath storage agar gambar lokal tetap bisa di-embed.
        config(['dompdf.options.chroot' => array_values(array_unique(array_filter([
            realpath(base_path()),
            realpath(storage_path()),
        ])))]);

        RateLimiter::for('login', function (Request $request) {
            $key = $request->input('email', '') . '|' . $request->ip();
            return Limit::perMinute(5)->by($key)->response(function () {
                return response()->json([
                    'message' => 'Terlalu banyak percobaan login. Silakan coba lagi dalam 1 menit.',
                ], 429);
            });
        });

        RateLimiter::for('register', function (Request $request) {
            return Limit::perMinute(3)->by($request->ip())->response(function () {
                return response()->json([
                    'message' => 'Terlalu banyak percobaan registrasi. Silakan coba lagi dalam 1 menit.',
                ], 429);
            });
        });

        RateLimiter::for('password-reset', function (Request $request) {
            return Limit::perMinute(3)->by($request->ip())->response(function () {
                return response()->json([
                    'message' => 'Terlalu banyak permintaan reset password. Silakan coba lagi dalam 1 menit.',
                ], 429);
            });
        });

        // Batasi tebakan password lama memakai token curian: per user, bukan per IP.
        RateLimiter::for('change-password', function (Request $request) {
            return Limit::perMinute(5)->by($request->user()?->id ?: $request->ip())->response(function () {
                return response()->json([
                    'message' => 'Terlalu banyak percobaan ganti password. Silakan coba lagi dalam 1 menit.',
                ], 429);
            });
        });

        RateLimiter::for('catalog-checkout', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip())->response(function () {
                return response()->json([
                    'message' => 'Terlalu banyak pesanan dalam waktu singkat. Silakan coba lagi dalam 1 menit.',
                ], 429);
            });
        });

        RateLimiter::for('catalog-pay', function (Request $request) {
            return Limit::perMinute(10)->by($request->ip())->response(function () {
                return response()->json([
                    'message' => 'Terlalu banyak percobaan pembayaran. Silakan coba lagi dalam 1 menit.',
                ], 429);
            });
        });

        RateLimiter::for('catalog-order-status', function (Request $request) {
            return Limit::perMinute(30)->by($request->ip())->response(function () {
                return response()->json([
                    'message' => 'Terlalu banyak permintaan. Silakan coba lagi dalam 1 menit.',
                ], 429);
            });
        });
    }
}
