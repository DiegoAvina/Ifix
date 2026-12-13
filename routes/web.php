<?php

use Illuminate\Support\Facades\Route;
use Lunar\Models\Product;

use App\Http\Controllers\AboutController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\LegalPageController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\SearchSuggestionController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ShippingController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SeoController;
use App\Http\Middleware\NormalizeCatalogQuery;
use App\Http\Controllers\Payment\PaymentController;
use App\Http\Controllers\Payment\MercadoPagoController;
use App\Http\Controllers\Payment\PaymentWebhookController;
use App\Http\Controllers\Shipping\EnviaWebhookController;



/*
|--------------------------------------------------------------------------
| TIENDA
|--------------------------------------------------------------------------
*/

Route::bind('product', function (string $value): Product {
    if (ctype_digit($value)) {
        return Product::query()->findOrFail((int) $value);
    }

    return Product::query()
        ->whereHas('urls', fn ($query) => $query->where('slug', $value)->where('default', true))
        ->firstOrFail();
});

Route::get('/', [HomeController::class, 'index'])
    ->name('home');

Route::get('/robots.txt', [SeoController::class, 'robots'])
    ->name('seo.robots');

Route::get('/sitemap.xml', [SeoController::class, 'sitemap'])
    ->name('seo.sitemap');

// Textos legales editables en el panel de Lunar (Páginas legales).
Route::get('/aviso-de-privacidad', [LegalPageController::class, 'privacy'])
    ->name('legal.privacy');

Route::get('/terminos-de-servicio', [LegalPageController::class, 'terms'])
    ->name('legal.terms');

Route::get('/legal/{slug}', [LegalPageController::class, 'show'])
    ->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')
    ->name('legal.show');

// Misión, visión y valores; se edita en el panel de Lunar (Nosotros).
Route::get('/nosotros', AboutController::class)
    ->name('about');

Route::get('/dashboard', function () {
    return redirect()->route('profile.edit');
})->middleware(['auth', 'verified'])->name('dashboard');


Route::get('/productos', [CatalogController::class, 'index'])
    ->middleware(NormalizeCatalogQuery::class)
    ->name('catalog.index');


Route::get('/categorias/{slug}', [CatalogController::class, 'category'])
    ->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')
    ->middleware(NormalizeCatalogQuery::class)
    ->name('catalog.category');


Route::get('/productos/{product}', ProductController::class)
    ->name('catalog.show');


/*
|--------------------------------------------------------------------------
| CARRITO
|--------------------------------------------------------------------------
*/

Route::get('/carrito', [CartController::class, 'index'])
    ->name('cart.index');


Route::get('/carrito/data', [CartController::class, 'data'])
    ->name('cart.data');


Route::post('/carrito/items', [CartController::class, 'store'])
    ->middleware('throttle:cart-actions')
    ->name('cart.items.store');


Route::patch('/carrito/items/{line}', [CartController::class, 'update'])
    ->middleware('throttle:cart-actions')
    ->name('cart.items.update');


Route::delete('/carrito/items/{line}', [CartController::class, 'destroy'])
    ->middleware('throttle:cart-actions')
    ->name('cart.items.destroy');


Route::delete('/carrito', [CartController::class, 'clear'])
    ->middleware('throttle:cart-actions')
    ->name('cart.clear');


/*
|--------------------------------------------------------------------------
| CHECKOUT
|--------------------------------------------------------------------------
|
| El checkout requiere que el cliente haya iniciado sesión.
|
*/




/*
|--------------------------------------------------------------------------
| ENVÍO
|--------------------------------------------------------------------------
*/

Route::post(
    '/shipping/postal-code',
    [ShippingController::class, 'update']
)->middleware('throttle:cart-actions')
    ->name('shipping.postal-code');


Route::delete(
    '/shipping/postal-code',
    [ShippingController::class, 'destroy']
)->middleware('throttle:cart-actions')
    ->name('shipping.postal-code.destroy');


/*
|--------------------------------------------------------------------------
| BÚSQUEDA
|--------------------------------------------------------------------------
*/

Route::get(
    '/api/search/suggestions',
    SearchSuggestionController::class
)->middleware('throttle:search-suggestions')
    ->name('search.suggestions');


/*
|--------------------------------------------------------------------------
| PERFIL DEL CLIENTE
|--------------------------------------------------------------------------
|
| Estas rutas requieren autenticación.
|
*/

Route::middleware('auth')->group(function () {

    Route::get(
        '/profile',
        [ProfileController::class, 'edit']
    )->name('profile.edit');


    Route::patch(
        '/profile',
        [ProfileController::class, 'update']
    )->name('profile.update');


    Route::delete(
        '/profile',
        [ProfileController::class, 'destroy']
    )->middleware('throttle:6,1,delete-account')
        ->name('profile.destroy');

});


/*
|--------------------------------------------------------------------------
| AUTENTICACIÓN BREEZE
|--------------------------------------------------------------------------
|
| /login
| /register
| /logout
| recuperación de contraseña
| verificación de correo
|
*/
// Comprar exige correo verificado; consultar pedidos ya hechos, no.
Route::middleware(['auth', 'verified'])->group(function () {

    Route::get('/checkout', [CheckoutController::class, 'index'])
        ->name('checkout.index');

    Route::post('/checkout/address', [CheckoutController::class, 'storeAddress'])
        ->name('checkout.address.store');

    Route::post('/checkout/address/{address}/shipping', [CheckoutController::class, 'useShippingAddress'])
        ->name('checkout.address.shipping');

    Route::post('/checkout/address/{address}/billing', [CheckoutController::class, 'useBillingAddress'])
        ->name('checkout.address.billing');

    Route::post('/checkout/place', [CheckoutController::class, 'place'])
        ->middleware('throttle:checkout-place')
        ->name('checkout.place');

});

Route::middleware('auth')->group(function () {

    Route::get('/checkout/confirmacion/{order}', [OrderController::class, 'show'])
        ->name('checkout.confirmation');

    Route::get('/mis-pedidos', [OrderController::class, 'index'])
        ->name('orders.index');

    // Estado del envío para refrescar el bloque "Envío" y su escena 3D.
    Route::get('/mis-pedidos/{order}/envio', [OrderController::class, 'shipment'])
        ->middleware('throttle:30,1')
        ->name('orders.shipment');

});


/*
|--------------------------------------------------------------------------
| PAGOS — MERCADO PAGO (Checkout Pro)
|--------------------------------------------------------------------------
|
| Iniciar el pago y las return URLs requieren sesión (son la Order del
| propio usuario). El webhook NO lleva sesión ni CSRF — lo llama el
| servidor de Mercado Pago, y su autenticidad se valida con x-signature
| (ver PaymentWebhookController y bootstrap/app.php).
|
*/

Route::middleware('auth')->group(function () {

    Route::post('/pagos/mercadopago/{orderId}', [PaymentController::class, 'payWithMercadoPago'])
        ->middleware('verified')
        ->name('payments.mercadopago.pay');

    Route::get('/pagos/mercadopago/success', [MercadoPagoController::class, 'success'])
        ->name('payments.mercadopago.success');

    Route::get('/pagos/mercadopago/failure', [MercadoPagoController::class, 'failure'])
        ->name('payments.mercadopago.failure');

    Route::get('/pagos/mercadopago/pending', [MercadoPagoController::class, 'pending'])
        ->name('payments.mercadopago.pending');

});


Route::post('/payments/mercadopago/webhook', [PaymentWebhookController::class, 'handle'])
    ->middleware('throttle:mercadopago-webhook')
    ->name('payments.mercadopago.webhook');

/*
| ENVÍOS — Envia (rastreo, Etapa 7). Lo llama el servidor de Envia, sin
| sesión ni CSRF; su autenticidad se valida con la firma HMAC
| (ver EnviaWebhookController y bootstrap/app.php).
*/
Route::post('/webhooks/envia', [EnviaWebhookController::class, 'handle'])
    ->middleware('throttle:envia-webhook')
    ->name('webhooks.envia');


require __DIR__.'/auth.php';
// Etiqueta PDF de una guía de Envia (solo personal del panel; ver el controlador).
Route::get('/lunar/envia/guias/{shipment}/etiqueta', \App\Http\Controllers\Admin\EnviaLabelController::class)
    ->name('admin.envia.label');
