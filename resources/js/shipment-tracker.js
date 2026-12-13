/**
 * Bloque "Envío" de Mis pedidos y del detalle del pedido.
 *
 * - Carga la escena 3D (three.js, en un chunk aparte) solo cuando el
 *   bloque entra en pantalla, y la libera al salir para no acumular
 *   contextos WebGL en páginas con muchos pedidos.
 * - Recuerda el último estado que el cliente vio de cada pedido: si el
 *   envío avanzó desde entonces, la escena recorre las etapas que faltan.
 * - Mientras no esté entregado, consulta el estado cada minuto (solo con
 *   la pestaña visible) y, si cambió, refresca el bloque y anima el paso.
 */
const POLL_MS = 60_000;
const DISPOSE_DELAY_MS = 4_000;
const RANK = { preparing: 0, in_transit: 1, out_for_delivery: 2, delivered: 3 };

let scenePromise = null;
const loadScene = () => (scenePromise ??= import('./shipment-scene/index.js'));

function supportsWebGL() {
    try {
        const canvas = document.createElement('canvas');

        return !!(window.WebGL2RenderingContext && canvas.getContext('webgl2'));
    } catch {
        return false;
    }
}

const isDark = () => document.documentElement.classList.contains('dark');

const storage = {
    get(key) {
        try {
            return window.localStorage.getItem(key);
        } catch {
            return null;
        }
    },
    set(key, value) {
        try {
            window.localStorage.setItem(key, value);
        } catch {
            // Modo privado o almacenamiento lleno: solo se pierde la animación de "ponerse al día".
        }
    },
};

function setup(section, { webgl, reducedMotion, trackers }) {
    const host = section.querySelector('[data-shipment-scene]');
    const caption = section.querySelector('[data-shipment-caption]');
    const status = section.querySelector('[data-shipment-status]');
    const url = section.dataset.shipmentUrl;
    const key = section.dataset.shipmentOrder ? `ifix:envio:${section.dataset.shipmentOrder}` : null;

    let state = section.dataset.shipmentState;
    let scene = null;
    let creating = false;
    let visible = false;
    let disposeTimer = null;

    // Desde dónde animar la primera vez: lo último que vio, o desde la bodega.
    const seen = key ? storage.get(key) : null;
    let from = seen in RANK && state in RANK && RANK[seen] <= RANK[state] ? seen : (state in RANK && !seen ? 'preparing' : state);

    // Sin escena (barra de avance de "Mis pedidos"): solo se actualiza el bloque.
    if (host && !webgl) {
        host.hidden = true;
    }

    const remember = () => key && state in RANK && storage.set(key, state);

    async function createScene() {
        if (scene || creating || !webgl || !host) {
            return;
        }
        creating = true;
        try {
            const { createShipmentScene } = await loadScene();
            if (!visible) {
                return;
            }
            scene = createShipmentScene(host, { state, from, night: isDark(), reducedMotion });
            from = state;
            remember();
            scene.start();
        } catch (error) {
            host.hidden = true;
            console.warn('No se pudo mostrar la escena 3D del envío.', error);
        } finally {
            creating = false;
        }
    }

    function disposeScene() {
        scene?.dispose();
        scene = null;
    }

    if (webgl && host) {
        new IntersectionObserver(([entry]) => {
            visible = entry.isIntersecting;
            clearTimeout(disposeTimer);
            if (visible) {
                if (scene) {
                    scene.start();
                } else {
                    createScene();
                }
            } else if (scene) {
                scene.stop();
                disposeTimer = setTimeout(disposeScene, DISPOSE_DELAY_MS);
            }
        }, { rootMargin: '150px 0px' }).observe(host);
    }

    function applyUpdate(data) {
        if (!data?.state || data.state === state) {
            return;
        }
        state = data.state;
        section.dataset.shipmentState = state;

        const head = section.querySelector('[data-shipment-head]');
        const steps = section.querySelector('[data-shipment-steps]');
        if (head && typeof data.head === 'string') {
            head.innerHTML = data.head;
        }
        if (steps && typeof data.steps === 'string') {
            steps.innerHTML = data.steps;
        }
        if (caption && data.headline) {
            caption.textContent = data.headline;
        }
        if (status && data.headline) {
            status.textContent = `Tu envío se actualizó: ${data.headline}.`;
        }

        if (scene) {
            scene.setState(state);
            remember();
        } else {
            // La escena se crea después: que recorra desde lo último visto.
            from = from in RANK && state in RANK && RANK[from] <= RANK[state] ? from : state;
        }
    }

    let lastPoll = Date.now();
    let inFlight = false;

    async function poll() {
        if (!url || state === 'delivered' || inFlight || document.visibilityState !== 'visible') {
            return;
        }
        inFlight = true;
        lastPoll = Date.now();
        try {
            const response = await fetch(url, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                cache: 'no-store',
            });
            if (response.ok) {
                applyUpdate(await response.json());
            }
        } catch {
            // Sin conexión: se reintenta en el siguiente ciclo.
        } finally {
            inFlight = false;
        }
    }

    trackers.push({
        poll,
        due: () => Date.now() - lastPoll >= POLL_MS,
        setNight: (on) => scene?.setNight(on),
    });
}

export default function initShipmentTrackers() {
    const sections = document.querySelectorAll('[data-shipment]');
    if (!sections.length) {
        return;
    }

    const trackers = [];
    const options = {
        webgl: supportsWebGL(),
        reducedMotion: window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false,
        trackers,
    };
    sections.forEach((section) => setup(section, options));

    // Un solo temporizador para todos los pedidos, escalonando las consultas.
    setInterval(() => {
        trackers.filter((t) => t.due()).forEach((t, i) => setTimeout(t.poll, i * 400));
    }, 5_000);
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') {
            trackers.filter((t) => t.due()).forEach((t, i) => setTimeout(t.poll, i * 400));
        }
    });

    // Tema claro/oscuro: la escena pasa a noche con las luces encendidas.
    new MutationObserver(() => {
        const dark = isDark();
        trackers.forEach((t) => t.setNight(dark));
    }).observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
}
