<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\AdminAuthController;
use App\Http\Controllers\AdminDashboardController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ForgotPasswordController;
use App\Http\Controllers\LedgerController;
use App\Http\Controllers\MarketplaceController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\ProductReviewController;
use App\Http\Controllers\PlatformVisitController;
use App\Http\Controllers\OtpController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PayoutController;
use App\Http\Controllers\PaystackController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ResetPasswordController;
use App\Http\Controllers\SharedCartController;
use App\Http\Controllers\StoreInsightsController;
use App\Http\Controllers\StoreReportController;
use App\Http\Controllers\StoreReviewController;
use App\Http\Controllers\SellerReportController;
use App\Http\Controllers\StoreTrackingController;
use App\Http\Controllers\StockUpController;
use App\Http\Controllers\TransactionsController;
use App\Http\Controllers\WhatsAppController;
use Illuminate\Support\Facades\Route;

// ------------------------------- Platform administration -------------------------------

Route::get('/admin/bootstrap/status', [AdminAuthController::class, 'bootstrapStatus'])->middleware('throttle:admin-bootstrap-status');
Route::post('/admin/bootstrap', [AdminAuthController::class, 'startBootstrap'])->middleware('throttle:admin-bootstrap');
Route::post('/admin/bootstrap/verify', [AdminAuthController::class, 'verifyBootstrap'])->middleware('throttle:admin-otp-verify');
Route::post('/admin/login', [AdminAuthController::class, 'login'])->middleware('throttle:admin-login');
Route::post('/admin/login/verify', [AdminAuthController::class, 'verifyLogin'])->middleware('throttle:admin-otp-verify');
Route::post('/admin/invitations/verify', [AdminAuthController::class, 'verifyInvitation'])->middleware('throttle:admin-otp-verify');
Route::post('/admin/platform-events', [AdminDashboardController::class, 'trackPlatformEvent'])->middleware('throttle:tracking');

Route::middleware(['auth:sanctum', 'admin'])->prefix('admin')->group(function () {
    Route::post('/logout', [AdminAuthController::class, 'logout']);
    Route::get('/me', [AdminAuthController::class, 'me']);
    Route::post('/invitations', [AdminAuthController::class, 'startInvitation'])->middleware('throttle:admin-invite');

    Route::get('/overview', [AdminDashboardController::class, 'overview']);
    Route::get('/stores', [AdminDashboardController::class, 'storePerformance']);
    Route::post('/sms/broadcast', [AdminDashboardController::class, 'broadcastSms'])->middleware('throttle:orders');
    Route::get('/messages', [AdminDashboardController::class, 'messages']);
    Route::put('/messages/template', [AdminDashboardController::class, 'saveMessageTemplate']);
    Route::get('/event-tracking', [AdminDashboardController::class, 'eventTracking']);
    Route::get('/users', [AdminDashboardController::class, 'users']);
    Route::get('/users/export', [AdminDashboardController::class, 'exportUsers']);
    Route::patch('/users/{user}/suspension', [AdminDashboardController::class, 'setSuspension']);
    Route::patch('/users/{user}/verification', [AdminDashboardController::class, 'setVerification']);
    Route::get('/orders', [AdminDashboardController::class, 'orders']);
    Route::get('/transactions', [AdminDashboardController::class, 'transactions']);
    Route::get('/reports', [AdminDashboardController::class, 'reports']);
    Route::patch('/reports/{report}', [AdminDashboardController::class, 'updateReport']);
    Route::get('/admins', [AdminDashboardController::class, 'admins']);
    Route::patch('/admins/{adminAccount}/status', [AdminDashboardController::class, 'setAdminStatus']);
    Route::patch('/admins/{adminAccount}/role', [AdminDashboardController::class, 'setAdminRole']);
    Route::get('/activity', [AdminDashboardController::class, 'activity']);
});



// ----------------------------------Authentication Routes--------------------------------------------

Route::post('/register', [AuthController::class, 'registerVendor'])->middleware('throttle:registration');
Route::post('/login', [AuthController::class, 'loginVendor'])->middleware('throttle:login');
Route::post('/buyer/register', [AuthController::class, 'registerBuyer'])->middleware('throttle:registration');
Route::post('/buyer/login', [AuthController::class, 'loginBuyer'])->middleware('throttle:buyer-login');
Route::post('/store/orders', [OrderController::class, 'createStoreOrder'])->middleware('throttle:orders');
Route::post('/store/orders/guest-history', [OrderController::class, 'fetchGuestOrders'])->middleware('throttle:orders');

Route::middleware(['auth:sanctum', 'role:BUYER'])->prefix('buyer')->group(function () {
    Route::post('/orders', [OrderController::class, 'createBuyerOrder'])->middleware('throttle:orders');
    Route::get('/orders', [OrderController::class, 'fetchBuyerOrders']);
    Route::get('/orders/{order}/handoff-code', [OrderController::class, 'getBuyerHandoffCode']);
    Route::post('/orders/{order}/confirmation-link', [OrderController::class, 'getBuyerConfirmationLink'])->middleware('throttle:orders');
});



Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logoutVendor']);
    Route::put('/update-profile', [AuthController::class, 'updateUser']);
    Route::get('/user', [AuthController::class, 'fetchUser']);
});
// ------------------------------------Product Routes------------------------------------------

Route::get('/show-products', [ProductController::class, 'showStore']);
Route::get('/stock-up/marketplace', [StockUpController::class, 'marketplace']);
Route::middleware(['auth:sanctum', 'role:SELLER'])->group(function () {
    Route::get('/stock-up/enterprises', [StockUpController::class, 'enterprises']);
    Route::post('/stock-up/enterprises/{enterprise}/apply', [StockUpController::class, 'apply']);
    Route::get('/stock-up/applications', [StockUpController::class, 'myApplications']);
    Route::get('/stock-up/enterprise-applications', [StockUpController::class, 'enterpriseApplications']);
    Route::patch('/stock-up/applications/{application}', [StockUpController::class, 'updateApplication']);
    Route::get('/stock-up/enterprises/{enterprise}/catalog', [StockUpController::class, 'catalog']);
    Route::get('/stock-up/listings', [StockUpController::class, 'listings']);
    Route::post('/stock-up/listings', [StockUpController::class, 'saveListing']);
    Route::delete('/stock-up/listings/{listing}', [StockUpController::class, 'deleteListing']);
});

Route::middleware(['auth:sanctum', 'role:SELLER'])->group(function () {
    Route::post('/create-product', [ProductController::class, 'createProduct']);
    Route::get('/products', [ProductController::class, 'fetchProducts']);
    Route::get('/get-one-product', [ProductController::class, 'fetchOneProduct']);
    Route::put('/update-product', [ProductController::class, 'updateProduct']);
    Route::delete('delete-product', [ProductController::class, 'deleteProduct']);
});

// -------------------------------------Order Routes-----------------------------------------------
Route::post('/create-order', [OrderController::class, 'createOrder'])->middleware(['auth:sanctum', 'role:BUYER', 'throttle:orders']);
Route::post('/delivered', [OrderController::class, 'getTokenAndUpdateStatus'])->middleware(['auth:sanctum', 'role:BUYER', 'throttle:orders']);

Route::middleware(['auth:sanctum', 'role:SELLER'])->group(function () {
    Route::get('/orders', [OrderController::class, 'fetchOrders']);
    Route::get('/get-one-order', [OrderController::class, 'fetchOneOrder']);
    Route::put('/update-order', [OrderController::class, 'updateOrder']);
    Route::delete('delete-order', [OrderController::class, 'deleteOrder']);
    Route::put('/update-status', [OrderController::class, 'updateStatus']);
    Route::post('/orders/{order}/confirmation-link', [OrderController::class, 'regenerateConfirmationLink'])->middleware('throttle:orders');
    Route::post('/orders/{order}/cod-handoff', [OrderController::class, 'verifyCodHandoff'])->middleware('throttle:orders');
    Route::post('/cod-debt/payment', [PaymentController::class, 'payCodDebt'])->middleware('throttle:orders');
});

// --------------------------------Dashboard Routes--------------------------------------------
Route::middleware(['auth:sanctum', 'role:SELLER'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'Dashboard']);
    Route::post('/seller/reports', [SellerReportController::class, 'store'])->middleware('throttle:reports');
});

// Reset password Endpoint Test

Route::post('/forgot-password', [ForgotPasswordController::class, 'sendResetLink'])->middleware('throttle:password-reset');
Route::post('/reset-password', [ResetPasswordController::class, 'resetPassword'])->middleware('throttle:password-reset-verify');

Route::get('/whatsapp/webhook', [WhatsAppController::class, 'verify']);
Route::post('/whatsapp/webhook', [WhatsAppController::class, 'webhook']);
Route::post('/send-otp', [OtpController::class, 'sendOtp'])->middleware('throttle:otp-send');
Route::post('/verify-otp', [OtpController::class, 'verifyOTP'])->middleware('throttle:otp-verify');

Route::get("/order-confirmation", [OrderController::class, 'getByToken'])->middleware('throttle:orders');

// -------------MArketplace-------------------------------------

Route::get('/market-products', [MarketplaceController::class, 'fetchProductsForShelf']);
Route::get('/market-sellers', [MarketplaceController::class, 'fetchSellersForMarket']);

//-------------------------- Payment API-----------------------------------------

Route::post('/moolre/callback', [PaymentController::class, 'receiveCallback']);
Route::middleware(['auth:sanctum', 'role:BUYER'])->post('/make-payment', [PaymentController::class, 'start']);
Route::middleware('auth:sanctum')->get('/moolre/latest', [PaymentController::class, 'checkStatus']);


// ----------------- Payout API----------------------------

Route::middleware(['auth:sanctum', 'role:SELLER'])->group(function () {
    Route::post("/verify-name", [PayoutController::class, 'verifyName']);
    Route::post("/transfer", [PayoutController::class, 'initiateTransfer']);
    Route::get('/payouts/{payout}/status', [PayoutController::class, 'checkTransferStatus']);
    Route::get("/payment-history",[TransactionsController::class, 'fetchPaymentHistory']);
    Route::get('/activate-ledger', [LedgerController::class, 'activateLedger']);
    Route::get("/balance-details",[TransactionsController::class, 'fetchBalance']);
    Route::get('/ledger',[LedgerController::class,'fetchLedger']);
});

// Paystack Account creator-----------------------------


Route::post('/paystack/create-account',[PaystackController::class,'createAccount'])->middleware(['auth:sanctum', 'role:SELLER']);

Route::post('/verify-transaction', [OrderController::class, 'verifyTransactionToken'])->middleware(['auth:sanctum', 'role:SELLER']);

// ----------------- Storefront analytics ----------------------------

Route::post('/track', [StoreTrackingController::class, 'track'])->middleware('throttle:tracking');
Route::post('/platform-visits', [PlatformVisitController::class, 'store'])->middleware('throttle:tracking');
Route::get('/store-insights', [StoreInsightsController::class, 'show'])->middleware(['auth:sanctum', 'role:SELLER']);
Route::post('/store-reports', [StoreReportController::class, 'store'])->middleware('throttle:reports');

// ----------------- Buy for me (shared carts) ----------------------------

Route::post('/shared-carts', [SharedCartController::class, 'store'])->middleware('throttle:orders');
Route::get('/shared-carts/{token}', [SharedCartController::class, 'show'])->middleware('throttle:orders');
Route::post('/shared-carts/{token}/checkout', [SharedCartController::class, 'checkout'])->middleware(['auth:sanctum', 'role:BUYER', 'throttle:orders']);

// ----------------- Seller ratings ----------------------------

Route::post('/reviews', [StoreReviewController::class, 'store'])->middleware(['auth:sanctum', 'role:BUYER', 'throttle:reports']);
Route::get('/stores/{store}/reviews', [StoreReviewController::class, 'index']);
Route::post('/product-reviews', [ProductReviewController::class, 'store'])->middleware(['auth:sanctum', 'role:BUYER', 'throttle:reports']);
Route::get('/products/{product}/reviews', [ProductReviewController::class, 'index']);
