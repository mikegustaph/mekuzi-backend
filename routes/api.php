<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\InsightsController;
use App\Http\Controllers\Api\InventoryController;
use App\Http\Controllers\Api\ProcurementController;
use App\Http\Controllers\Api\RestaurantController;
use App\Http\Controllers\Api\TradingController;
use App\Http\Middleware\AcknowledgeOfflineOperation;
use App\Http\Middleware\RequireActiveUser;
use App\Http\Middleware\ResolveRestaurantMembership;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::prefix('auth')->group(function (): void {
        Route::middleware('throttle:account-access')->group(function (): void {
            Route::post('register', [AccountController::class, 'register'])->name('account.register');
            Route::post('login', [AccountController::class, 'login'])->name('account.login');
            Route::post('forgot-password', [AccountController::class, 'forgot'])->name('account.forgot');
            Route::post('reset-password', [AccountController::class, 'reset'])->name('account.reset');
        });
        Route::middleware(['auth:sanctum', RequireActiveUser::class])->group(function (): void {
            Route::get('me', [AccountController::class, 'me']);
            Route::post('renew', [AccountController::class, 'renew'])->middleware('throttle:10,1');
            Route::post('logout', [AccountController::class, 'logout']);
        });
    });
    Route::middleware(['auth:sanctum', RequireActiveUser::class])->group(function (): void {
        Route::post('restaurant-invitations/accept', [RestaurantController::class, 'accept'])
            ->middleware('throttle:10,1')->name('restaurant.accept');
        Route::prefix('restaurants/{restaurant}')->whereNumber('restaurant')
            ->middleware([ResolveRestaurantMembership::class, AcknowledgeOfflineOperation::class])->group(function (): void {
                Route::get('', [RestaurantController::class, 'show']);
                Route::get('dashboard', [TradingController::class, 'dashboard'])->name('trading.dashboard');
                Route::get('menu', [TradingController::class, 'menu']);
                Route::post('menu/categories', [TradingController::class, 'category'])->name('trading.category');
                Route::post('menu/items', [TradingController::class, 'item'])->name('trading.menu-item');
                Route::post('sales-tax', [TradingController::class, 'tax'])->name('trading.tax');
                Route::get('sales', [TradingController::class, 'sales']);
                Route::post('sales', [TradingController::class, 'checkout'])->name('trading.sale');
                Route::get('sales/{sale}', [TradingController::class, 'show'])->whereNumber('sale');
                Route::post('sales/{sale}/print-attempts', [TradingController::class, 'recordPrint'])->whereNumber('sale')->name('receipt.attempt');
                Route::post('sales/{sale}/payments', [TradingController::class, 'pay'])->whereNumber('sale')->name('trading.payment');
                Route::post('sales/{sale}/reverse', [TradingController::class, 'reverse'])->whereNumber('sale')->name('trading.reverse');

                Route::get('customers', [CustomerController::class, 'index']);
                Route::post('customers', [CustomerController::class, 'store'])->name('customer.create');
                Route::prefix('customers/{customer}')->whereUuid('customer')->group(function (): void {
                    Route::get('', [CustomerController::class, 'show']);
                    Route::post('update', [CustomerController::class, 'update']);
                    Route::get('sales/{sale}', [TradingController::class, 'customerSale'])->whereNumber('sale');
                    Route::post('sales/{sale}/payments', [TradingController::class, 'customerPayment'])->whereNumber('sale')->name('trading.customer-payment');
                    Route::post('sales/{sale}/print-attempts', [TradingController::class, 'customerPrint'])->whereNumber('sale')->name('receipt.customer-attempt');
                });

                Route::get('expense-categories', [ProcurementController::class, 'categories']);
                foreach (['expenses' => ['expenses', 'expense'], 'shopping-lists' => ['shopping_lists', 'shopping']] as $path => [$table, $name]) {
                    Route::get($path, [ProcurementController::class, 'index'])->defaults('recordType', $table);
                    Route::post($path, [ProcurementController::class, 'store'])->defaults('recordType', $table)->name('procurement.'.$name);
                    Route::get($path.'/{record}', [ProcurementController::class, 'show'])->whereNumber('record')->defaults('recordType', $table);
                    Route::post($path.'/{record}/review', [ProcurementController::class, 'review'])
                        ->whereNumber('record')->defaults('recordType', $table)->name('procurement.review-'.$name);
                }
                Route::post('shopping-lists/{record}/purchase', [ProcurementController::class, 'purchase'])
                    ->whereNumber('record')->name('procurement.purchase');
                Route::get('inventory', [InventoryController::class, 'index']);
                Route::post('inventory', [InventoryController::class, 'ingredient'])->name('inventory.ingredient');
                Route::get('inventory/{stock}/movements', [InventoryController::class, 'movements'])->whereNumber('stock');
                Route::post('inventory/{stock}/adjustments', [InventoryController::class, 'adjust'])->whereNumber('stock')->name('inventory.adjust');
                Route::get('menu/items/{item}/recipe', [InventoryController::class, 'recipe'])->whereNumber('item');
                Route::post('menu/items/{item}/recipe', [InventoryController::class, 'saveRecipe'])->whereNumber('item')->name('inventory.recipe');
                Route::get('reports', [InsightsController::class, 'reports']);
                Route::get('notifications', [InsightsController::class, 'notifications']);
                Route::post('notifications/{notification}/read', [InsightsController::class, 'readNotification'])->whereNumber('notification');
                Route::get('audit', [InsightsController::class, 'audit']);
                Route::post('invitations', [RestaurantController::class, 'invite'])
                    ->middleware('throttle:10,1')->name('restaurant.invite');
            });
    });
});
