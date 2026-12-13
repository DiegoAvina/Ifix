@php
$variantId = $product->variantId;

$inventory = $product->inventory;

$stock = (int) ($inventory->stock ?? 0);

$minQuantity = max(1, (int) ($inventory->minQuantity ?? 1));

$quantityIncrement = max(1, (int) ($inventory->quantityIncrement ?? 1));

$maxQuantity = (int) ($inventory->maxQuantity ?? 0);

/*
|--------------------------------------------------------------------------
| Disponibilidad real
|--------------------------------------------------------------------------
|
| $inventory->available ya viene calculado con la API real de Lunar
| (ProductVariant::canBeFulfilledAtQuantity), y contempla las tres
| reglas de "purchasable" ('always', 'in_stock', 'in_stock_or_on_backorder').
|
| stock > 0
| → Disponible
|
| stock = 0 pero available (always / in_stock_or_on_backorder)
| → Disponible bajo pedido
|
| no available
| → Agotado
|
*/

$available = (bool) $inventory->available;

$canPurchase = $variantId && $available;

$initialQty = $minQuantity + (($minQuantity % $quantityIncrement === 0)
    ? 0
    : $quantityIncrement - ($minQuantity % $quantityIncrement));
@endphp



<div
    x-data='{
    qty: {{ $initialQty }},

    loading: false,

    added: false,

    error: null,

    maxStock: {{ $maxQuantity }},

    minQuantity: {{ $minQuantity }},

    quantityIncrement: {{ $quantityIncrement }},

    variantId: {{ $variantId ?? "null" }},

    showBar: false,


    /*
    |--------------------------------------------------------------------------
    | Barra de compra fija (solo móvil)
    |--------------------------------------------------------------------------
    |
    | Aparece cuando los botones principales no están en pantalla.
    */

    init() {

        if (!("IntersectionObserver" in window) || !this.$refs.actions) {
            return;
        }

        new IntersectionObserver(([entry]) => {
            this.showBar = !entry.isIntersecting;
        }).observe(this.$refs.actions);

    },


    /*
    |--------------------------------------------------------------------------
    | Agregar al carrito
    |--------------------------------------------------------------------------
    */

    async addToCart() {

        if (this.loading) {
            return;
        }

        if (!this.variantId) {

            this.error =
                "Este producto no tiene una variante disponible.";

            return;
        }

        this.validateQuantity();

        if (this.error) {
            return;
        }

        this.loading = true;

        this.added = false;

        this.error = null;


        try {

            const csrfElement =
                document.querySelector(
                    "meta[name=\"csrf-token\"]"
                );


            if (!csrfElement) {

                throw new Error(
                    "No se encontró el token CSRF."
                );

            }


            const response = await fetch(
                "{{ $product->addToCartUrl }}",
                {
                    method: "POST",

                    headers: {
                        "Content-Type": "application/json",

                        "Accept": "application/json",

                        "X-CSRF-TOKEN":
                            csrfElement.content
                    },

                    body: JSON.stringify({

                        variant_id:
                            this.variantId,

                        quantity:
                            this.qty

                    })
                }
            );

const contentType =
    response.headers.get("content-type") || "";

let data;

if (contentType.includes("application/json")) {

    data = await response.json();

} else {

    const text = await response.text();

    console.error(
        "Respuesta no JSON del servidor:",
        text
    );

    throw new Error(
        "El servidor devolvió una respuesta inesperada."
    );
}


console.log(
    "CARRITO:",
    data
);

            if (!response.ok) {

                throw new Error(
                    data?.message ||
                    "No se pudo agregar el producto al carrito."
                );

            }


            if (!data.success) {

                throw new Error(
                    data?.message ||
                    "No se pudo agregar el producto al carrito."
                );

            }


            /*
            |--------------------------------------------------------------------------
            | Producto agregado correctamente
            |--------------------------------------------------------------------------
            */

            this.added = true;


            /*
            |--------------------------------------------------------------------------
            | Notificar al resto de la tienda
            |--------------------------------------------------------------------------
            */

            window.dispatchEvent(

                new CustomEvent(
                    "cart-updated",
                    {
                        detail: data.cart
                    }
                )

            );

            window.ifixCartAdded({
                sourceImage: document.querySelector("[data-product-main-image]"),
                {{-- x-data va entre comillas simples: sin comillas ni < > & sueltos. --}}
                name: {!! json_encode($product->name, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!},
                quantity: this.qty,
            });


            /*
            |--------------------------------------------------------------------------
            | Ocultar mensaje después de unos segundos
            |--------------------------------------------------------------------------
            */

            setTimeout(() => {

                this.added = false;

            }, 3000);


        } catch (error) {

            console.error(
                "Error agregando al carrito:",
                error
            );


            this.error =
                error.message ||
                "Ocurrió un error al agregar el producto.";


        } finally {

            this.loading = false;

        }

    },


    /*
    |--------------------------------------------------------------------------
    | Comprar ahora
    |--------------------------------------------------------------------------
    */

    async buyNow() {

        if (this.loading) {
            return;
        }


        if (!this.variantId) {

            this.error =
                "Este producto no tiene una variante disponible.";

            return;
        }


        this.validateQuantity();


        if (this.error) {
            return;
        }


        this.loading = true;

        this.error = null;


        try {

            const csrfElement =
                document.querySelector(
                    "meta[name=\"csrf-token\"]"
                );


            if (!csrfElement) {

                throw new Error(
                    "No se encontró el token CSRF."
                );

            }


            const response = await fetch(
                "{{ $product->addToCartUrl }}",
                {
                    method: "POST",

                    headers: {

                        "Content-Type":
                            "application/json",

                        "Accept":
                            "application/json",

                        "X-CSRF-TOKEN":
                            csrfElement.content

                    },

                    body: JSON.stringify({

                        variant_id:
                            this.variantId,

                        quantity:
                            this.qty

                    })

                }
            );


            const contentType =
    response.headers.get("content-type") || "";

let data;

if (contentType.includes("application/json")) {

    data = await response.json();

} else {

    const text = await response.text();

    console.error(
        "Respuesta no JSON del servidor:",
        text
    );

    throw new Error(
        "El servidor devolvió una respuesta inesperada."
    );
}


console.log(
    "COMPRA AHORA:",
    data
);


if (!response.ok) {

    throw new Error(
        data?.message ||
        "No se pudo agregar el producto al carrito."
    );

}


if (!data.success) {

    throw new Error(
        data?.message ||
        "No se pudo agregar el producto al carrito."
    );

}

            /*
            |--------------------------------------------------------------------------
            | Actualizar carrito
            |--------------------------------------------------------------------------
            */

            window.dispatchEvent(

                new CustomEvent(
                    "cart-updated",
                    {
                        detail: data.cart
                    }
                )

            );


            /*
            |--------------------------------------------------------------------------
            | Ir al checkout
            |--------------------------------------------------------------------------
            */

            window.location.href =
                "{{ route('checkout.index') }}";


        } catch (error) {

            console.error(
                "Error en comprar ahora:",
                error
            );


            this.error =
                error.message ||
                "Ocurrió un error al procesar la compra.";


        } finally {

            this.loading = false;

        }

    },


    /*
    |--------------------------------------------------------------------------
    | Aumentar cantidad
    |--------------------------------------------------------------------------
    |
    | Avanza según quantity_increment del variant, no
    | necesariamente de 1 en 1. La validación real siempre
    | ocurre también en el servidor.
    */
    increase() {

        if (this.loading) {
            return;
        }

        this.qty = window.quantityRules.next(
            this.qty,
            this.minQuantity,
            this.quantityIncrement,
            this.maxStock
        );
    },


    /*
    |--------------------------------------------------------------------------
    | Disminuir cantidad
    |--------------------------------------------------------------------------
    */

    decrease() {

        if (this.loading) {
            return;
        }

        this.qty = window.quantityRules.prev(
            this.qty,
            this.minQuantity,
            this.quantityIncrement
        );
    },


    /*
    |--------------------------------------------------------------------------
    | Validar cantidad
    |--------------------------------------------------------------------------
    |
    | Corrige en el frontend cualquier cantidad que no respete
    | min_quantity / quantity_increment / stock disponible. El
    | backend (CartService + validadores de Lunar) siempre vuelve
    | a validar esto de forma independiente.
    */

    validateQuantity() {

        if (this.maxStock <= 0) {

            this.qty = window.quantityRules.floor(
                this.minQuantity,
                this.quantityIncrement
            );

            this.error =
                "Este producto está agotado.";

            return;
        }


        const normalized = window.quantityRules.normalize(
            this.qty || 0,
            this.minQuantity,
            this.quantityIncrement
        );


        if (normalized > this.maxStock) {

            this.qty = window.quantityRules.clampToMax(
                this.minQuantity,
                this.quantityIncrement,
                this.maxStock
            );

            this.error =
                `Solo hay ${this.maxStock} piezas disponibles.`;

            return;
        }


        if (normalized !== this.qty) {

            this.qty = normalized;

            this.error = this.quantityIncrement > 1
                ? `La cantidad debe ser en incrementos de ${this.quantityIncrement}.`
                : null;

            return;
        }


        this.error = null;

    }

}'

    class="min-w-0 rounded-3xl border border-neutral-200 bg-white p-5 sm:p-8">


    {{-- ================================================================ --}}
    {{-- MARCA Y SKU --}}
    {{-- ================================================================ --}}

    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px]">
        <span class="font-extrabold uppercase tracking-[0.18em] text-[#bd7710]">
            {{ $product->brand->name ?? 'IFIX' }}
        </span>

        @if($product->inventory->sku)
            <span class="h-3 w-px bg-neutral-300" aria-hidden="true"></span>
            <span class="break-all uppercase tracking-wide text-neutral-500">
                SKU: {{ $product->inventory->sku }}
            </span>
        @endif
    </div>


    {{-- ================================================================ --}}
    {{-- NOMBRE --}}
    {{-- ================================================================ --}}

    <h1
        class="mt-2 break-words font-heading text-[1.4rem] font-extrabold leading-tight tracking-tight text-neutral-950 [hyphens:auto] sm:text-3xl lg:text-[2.35rem]" lang="es">
        {{ $product->name }}
    </h1>


    {{-- ================================================================ --}}
    {{-- PRECIO Y DISPONIBILIDAD --}}
    {{-- ================================================================ --}}

    <div class="mt-5 flex flex-wrap items-end justify-between gap-x-6 gap-y-3">

        <div>
            <div class="flex flex-wrap items-baseline gap-x-3">
                <p class="font-heading text-3xl font-extrabold tracking-tight text-neutral-950 tabular-nums sm:text-4xl">
                    {{ $product->price->formatted }}
                </p>

                @if ($product->price->compareFormatted)
                    <p class="flex items-baseline gap-x-2 text-sm tabular-nums text-neutral-500 sm:text-base">
                        <span class="sr-only">Precio anterior:</span>
                        <s>{{ $product->price->compareFormatted }}</s>
                        <span class="font-extrabold text-red-700 dark:text-red-400">-{{ $product->price->discountPercent }}%</span>
                    </p>
                @endif
            </div>

            <p class="mt-1 text-xs text-neutral-500">IVA incluido.</p>
        </div>

        {{-- Disponibilidad --}}
        <div role="status" class="text-right">
            @if($available && $stock > 0)
                <p class="inline-flex items-center gap-2 text-sm font-bold text-emerald-700">
                    <span class="relative flex h-2.5 w-2.5">
                        <span class="absolute inline-flex h-full w-full motion-safe:animate-ping rounded-full bg-emerald-400 opacity-75"></span>
                        <span class="relative inline-flex h-2.5 w-2.5 rounded-full bg-emerald-500"></span>
                    </span>
                    Disponible
                </p>
                <p class="mt-0.5 text-xs text-neutral-500">
                    {{ $stock }} {{ $stock === 1 ? 'pieza disponible' : 'piezas disponibles' }} para entrega.
                </p>
            @elseif($available)
                <p class="inline-flex items-center gap-2 text-sm font-bold text-amber-800">
                    <span class="h-2.5 w-2.5 rounded-full bg-amber-500"></span>
                    Disponible bajo pedido
                </p>
                <p class="mt-0.5 text-xs text-neutral-500">El tiempo de entrega puede variar.</p>
            @else
                <p class="inline-flex items-center gap-2 text-sm font-bold text-red-700">
                    <span class="h-2.5 w-2.5 rounded-full bg-red-500"></span>
                    Agotado
                </p>
                <p class="mt-0.5 text-xs text-neutral-500">Actualmente no tenemos unidades disponibles.</p>
            @endif
        </div>

    </div>


    {{-- ================================================================ --}}
    {{-- FICHA TÉCNICA (panel: grupo "Ficha técnica" del producto) --}}
    {{-- ================================================================ --}}

    @if (count($product->facts))
        <dl class="mt-5 flex flex-wrap gap-2">
            @foreach ($product->facts as $fact)
                <div class="inline-flex items-center gap-2 rounded-full bg-neutral-100 py-1.5 pl-2.5 pr-3.5">
                    <span class="material-symbols-outlined text-lg text-[#bd7710]" aria-hidden="true">{{ $fact['icon'] }}</span>
                    <dt class="text-[11px] font-semibold uppercase tracking-wide text-neutral-500">{{ $fact['label'] }}</dt>
                    <dd class="text-sm font-bold text-neutral-900">{{ $fact['value'] }}</dd>
                </div>
            @endforeach
        </dl>
    @endif


    <div class="my-6 border-t border-neutral-200"></div>


    {{-- ================================================================ --}}
    {{-- CANTIDAD Y AGREGAR (en la misma fila) --}}
    {{-- ================================================================ --}}

    <label for="product-qty" class="mb-2 block text-xs font-bold uppercase tracking-wide text-neutral-500">
        Cantidad
    </label>

    <div x-ref="actions" class="space-y-3">

        <p class="sr-only" aria-live="polite" x-text="added ? 'Producto agregado al carrito' : ''"></p>

        <div class="flex gap-3">

            <div class="flex h-12 w-32 shrink-0 items-center overflow-hidden rounded-full border border-neutral-200">

                <button
                    type="button"
                    @click="decrease()"
                    :disabled="loading || qty <= quantityRules.floor(minQuantity, quantityIncrement)"
                    class="flex h-full w-10 items-center justify-center text-xl font-semibold text-neutral-800 transition hover:bg-neutral-100 disabled:cursor-not-allowed disabled:opacity-40"
                    aria-label="Disminuir cantidad">
                    −
                </button>

                <input
                    id="product-qty"
                    x-model.number="qty"
                    @input="validateQuantity()"
                    @change="validateQuantity()"
                    type="number"
                    min="{{ $minQuantity }}"
                    step="{{ $quantityIncrement }}"
                    :disabled="loading || {{ $canPurchase ? 'false' : 'true' }}"
                    inputmode="numeric"
                    class="w-full min-w-0 border-0 bg-transparent text-center text-base font-semibold text-neutral-900 [appearance:textfield] focus:ring-0 sm:text-sm [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none"
                    aria-label="Cantidad">

                <button
                    type="button"
                    @click="increase()"
                    :disabled="loading || qty >= maxStock"
                    class="flex h-full w-10 items-center justify-center text-xl font-semibold text-neutral-800 transition hover:bg-neutral-100 disabled:cursor-not-allowed disabled:opacity-40"
                    aria-label="Aumentar cantidad">
                    +
                </button>

            </div>

            {{-- Agregar al carrito --}}
            <button
                type="button"
                @click="addToCart()"
                :disabled="loading || {{ $canPurchase ? 'false' : 'true' }}"
                class="flex h-12 min-w-0 flex-1 items-center justify-center gap-2 rounded-full bg-[#f5a623] px-5 text-sm font-extrabold text-neutral-950 transition hover:bg-amber-400 active:scale-[.99] disabled:cursor-not-allowed disabled:bg-neutral-200 disabled:text-neutral-500">
                <template x-if="loading">
                    <svg class="h-5 w-5 animate-spin" viewBox="0 0 24 24" fill="none">
                        <circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="3" class="opacity-30" />
                        <path d="M21 12a9 9 0 0 1-9 9" stroke="currentColor" stroke-width="3" stroke-linecap="round" />
                    </svg>
                </template>

                <template x-if="!loading && !added">
                    <span class="material-symbols-outlined">shopping_cart</span>
                </template>

                <template x-if="!loading && added">
                    <span class="material-symbols-outlined">check_circle</span>
                </template>

                <span class="truncate" x-text="loading ? 'Agregando...' : added ? 'Agregado al carrito' : 'Agregar al carrito'"></span>
            </button>

        </div>

        {{-- Comprar ahora --}}
        <button
            type="button"
            @click="buyNow()"
            :disabled="loading || {{ $canPurchase ? 'false' : 'true' }}"
            class="flex h-12 w-full items-center justify-center gap-2 rounded-full bg-neutral-950 px-6 text-sm font-bold text-white transition hover:bg-neutral-800 active:scale-[.99] disabled:cursor-not-allowed disabled:bg-neutral-200 disabled:text-neutral-400 dark:bg-white dark:text-neutral-950 dark:hover:bg-neutral-200">
            <span class="material-symbols-outlined" aria-hidden="true">bolt</span>
            Comprar ahora
        </button>

    </div>


    {{-- ================================================================ --}}
    {{-- ERROR --}}
    {{-- ================================================================ --}}

    <template x-if="error">
        <div role="alert" class="mt-4 flex items-start gap-3 rounded-2xl border border-error/20 bg-error-container px-4 py-3 text-sm text-on-error-container">
            <span class="material-symbols-outlined">error</span>
            <p x-text="error"></p>
        </div>
    </template>


    {{-- ================================================================ --}}
    {{-- ENVÍO --}}
    {{-- ================================================================ --}}

    @include('products.partials.shipping')


    {{-- ================================================================ --}}
    {{-- BENEFICIOS (compactos, en una fila) --}}
    {{-- ================================================================ --}}

    <ul class="mt-6 grid grid-cols-3 gap-2 border-t border-neutral-200 pt-5 text-center">
        @foreach([
            ['icon' => 'lock', 'title' => 'Pago seguro', 'text' => 'Transacciones protegidas'],
            ['icon' => 'local_shipping', 'title' => 'Todo México', 'text' => 'Paqueterías confiables'],
            ['icon' => 'support_agent', 'title' => 'Te ayudamos', 'text' => 'Antes y después de comprar'],
        ] as $reason)
            <li class="flex flex-col items-center gap-1">
                <span class="material-symbols-outlined text-[22px] text-[#bd7710]" aria-hidden="true">{{ $reason['icon'] }}</span>
                <p class="text-xs font-bold text-neutral-900">{{ $reason['title'] }}</p>
                <p class="hidden text-[11px] leading-4 text-neutral-500 sm:block">{{ $reason['text'] }}</p>
            </li>
        @endforeach
    </ul>


    {{-- ================================================================ --}}
    {{-- BARRA DE COMPRA FIJA (MÓVIL) --}}
    {{-- ================================================================ --}}

    @if ($canPurchase)
    <div
        x-show="showBar"
        x-transition:enter="transition duration-200 ease-out"
        x-transition:enter-start="translate-y-full"
        x-transition:enter-end="translate-y-0"
        x-transition:leave="transition duration-150 ease-in"
        x-transition:leave-start="translate-y-0"
        x-transition:leave-end="translate-y-full"
        class="fixed inset-x-0 bottom-0 z-40 border-t border-neutral-200 bg-white/95 px-4 pt-3 dark:bg-[#17191b]/95 pb-[max(0.75rem,env(safe-area-inset-bottom))] shadow-[0_-8px_24px_rgba(0,0,0,.08)] backdrop-blur lg:hidden"
        style="display:none">

        <div class="mx-auto flex max-w-xl items-center gap-3">

            <div class="min-w-0 flex-1">
                <p class="truncate text-xs text-neutral-500">{{ $product->name }}</p>
                <p class="font-heading text-lg font-extrabold leading-tight text-neutral-950 tabular-nums">
                    {{ $product->price->formatted }}
                </p>
            </div>

            <button
                type="button"
                @click="addToCart()"
                :disabled="loading"
                class="flex shrink-0 items-center justify-center gap-1.5 rounded-full bg-[#f5a623] px-5 py-3 text-sm font-extrabold text-neutral-950 shadow-sm transition active:scale-[.98] disabled:opacity-60">
                <span class="material-symbols-outlined text-xl" aria-hidden="true"
                    x-text="added ? 'check_circle' : 'shopping_cart'">shopping_cart</span>
                <span x-text="loading ? 'Agregando...' : added ? 'Agregado' : 'Agregar'">Agregar</span>
            </button>

        </div>

    </div>
    @endif

</div>