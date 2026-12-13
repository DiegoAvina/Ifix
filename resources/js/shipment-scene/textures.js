/**
 * Texturas procedurales (canvas) de la escena de envío: asfalto con
 * líneas, pasto, banqueta, aplanado, teja, lámina, madera, cartón y los
 * rótulos de la marca. Sin imágenes externas: todo se dibuja aquí, así
 * que la CSP (img-src) y el peso de la página no cambian.
 */
import * as THREE from 'three';

const BRAND = '#f5a623';

export function rng(seed = 1) {
    let a = seed >>> 0;

    return () => {
        a = (a + 0x6d2b79f5) | 0;
        let t = Math.imul(a ^ (a >>> 15), 1 | a);
        t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;

        return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
}

function canvas(w, h, draw) {
    const c = document.createElement('canvas');
    c.width = w;
    c.height = h;
    draw(c.getContext('2d'), w, h);

    return c;
}

function texture(c, { repeat = [1, 1], color = true, anisotropy = 8 } = {}) {
    const t = new THREE.CanvasTexture(c);
    t.colorSpace = color ? THREE.SRGBColorSpace : THREE.NoColorSpace;
    t.wrapS = t.wrapT = THREE.RepeatWrapping;
    t.repeat.set(repeat[0], repeat[1]);
    t.anisotropy = anisotropy;

    return t;
}

function speckle(ctx, w, h, random, count, colors, size = 2, alpha = [0.2, 0.7]) {
    for (let i = 0; i < count; i++) {
        ctx.globalAlpha = alpha[0] + random() * (alpha[1] - alpha[0]);
        ctx.fillStyle = colors[Math.floor(random() * colors.length)];
        const s = 0.5 + random() * size;
        ctx.fillRect(random() * w, random() * h, s, s);
    }

    ctx.globalAlpha = 1;
}

/** Ruido en escala de grises para mapas de rugosidad. */
function roughCanvas(seed, base, spread, w = 256, h = 256) {
    const random = rng(seed);

    return canvas(w, h, (ctx) => {
        ctx.fillStyle = `rgb(${base},${base},${base})`;
        ctx.fillRect(0, 0, w, h);
        for (let i = 0; i < w * h * 0.25; i++) {
            const v = Math.max(0, Math.min(255, base + (random() - 0.5) * spread * 2));
            ctx.fillStyle = `rgb(${v},${v},${v})`;
            ctx.fillRect(random() * w, random() * h, 1.5, 1.5);
        }
    });
}

/**
 * Carretera: un mosaico de 8 m de largo (eje U) por el ancho del arroyo
 * (eje V). Líneas blancas de orilla y línea central amarilla discontinua.
 */
export function roadTextures(tileMeters) {
    const random = rng(7);
    const W = 1024;
    const H = 512;
    const px = W / tileMeters;

    const map = canvas(W, H, (ctx) => {
        ctx.fillStyle = '#3a3c3f';
        ctx.fillRect(0, 0, W, H);
        speckle(ctx, W, H, random, 60000, ['#2b2d30', '#4a4c50', '#56585c', '#232427'], 2.2);

        // Manchas de aceite y parches de reparación.
        for (let i = 0; i < 6; i++) {
            const g = ctx.createRadialGradient(0, 0, 0, 0, 0, 60 + random() * 60);
            g.addColorStop(0, 'rgba(20,20,22,0.35)');
            g.addColorStop(1, 'rgba(20,20,22,0)');
            ctx.save();
            ctx.translate(random() * W, H * (0.3 + random() * 0.4));
            ctx.scale(2.2, 1);
            ctx.fillStyle = g;
            ctx.fillRect(-140, -140, 280, 280);
            ctx.restore();
        }

        // Grietas finas.
        ctx.strokeStyle = 'rgba(15,15,16,0.55)';
        ctx.lineWidth = 1.2;
        for (let i = 0; i < 9; i++) {
            ctx.beginPath();
            let x = random() * W;
            let y = random() * H;
            ctx.moveTo(x, y);
            for (let k = 0; k < 8; k++) {
                x += (random() - 0.3) * 26;
                y += (random() - 0.5) * 18;
                ctx.lineTo(x, y);
            }
            ctx.stroke();
        }

        const edge = 0.32 * (H / 8);
        ctx.fillStyle = '#e9e7df';
        ctx.globalAlpha = 0.92;
        ctx.fillRect(0, edge, W, 0.13 * (H / 8));
        ctx.fillRect(0, H - edge - 0.13 * (H / 8), W, 0.13 * (H / 8));

        ctx.fillStyle = '#f2b51c';
        const dash = 3 * px;
        for (let x = 0.5 * px; x < W; x += tileMeters * px / 2) {
            ctx.fillRect(x, H / 2 - 0.08 * (H / 8), dash * 0.66, 0.16 * (H / 8));
        }
        ctx.globalAlpha = 1;

        // Desgaste encima de la pintura.
        speckle(ctx, W, H, random, 9000, ['#3a3c3f', '#2f3134'], 1.8, [0.3, 0.8]);
    });

    return {
        map: texture(map),
        roughnessMap: texture(roughCanvas(11, 225, 30), { color: false }),
    };
}

export function grassTextures() {
    const random = rng(3);
    const S = 1024;

    const map = canvas(S, S, (ctx) => {
        ctx.fillStyle = '#527732';
        ctx.fillRect(0, 0, S, S);
        // Manchas grandes (pasto seco, zonas húmedas) que se repiten sin costuras.
        for (let i = 0; i < 260; i++) {
            const r = 40 + random() * 120;
            const roll = random();
            const shade = roll > 0.7 ? 'rgba(150,150,70,0.22)' : roll > 0.35 ? 'rgba(98,140,52,0.22)' : 'rgba(40,70,28,0.25)';
            const x = random() * S;
            const y = random() * S;
            for (const ox of [-S, 0, S]) {
                for (const oy of [-S, 0, S]) {
                    const g = ctx.createRadialGradient(x + ox, y + oy, 0, x + ox, y + oy, r);
                    g.addColorStop(0, shade);
                    g.addColorStop(1, 'rgba(0,0,0,0)');
                    ctx.fillStyle = g;
                    ctx.fillRect(x + ox - r, y + oy - r, r * 2, r * 2);
                }
            }
        }
        for (let i = 0; i < 90000; i++) {
            const x = random() * S;
            const y = random() * S;
            ctx.strokeStyle = ['#5f9137', '#3e6a26', '#76a646', '#36591f', '#8aa94c'][Math.floor(random() * 5)];
            ctx.globalAlpha = 0.35 + random() * 0.5;
            ctx.lineWidth = 1;
            ctx.beginPath();
            ctx.moveTo(x, y);
            ctx.lineTo(x + (random() - 0.5) * 3, y - 2 - random() * 5);
            ctx.stroke();
        }
        ctx.globalAlpha = 1;
    });

    return { map: texture(map), roughnessMap: texture(roughCanvas(5, 235, 18), { color: false }) };
}

export function concreteTexture(seed = 9, joint = 4) {
    const random = rng(seed);
    const S = 512;

    return texture(canvas(S, S, (ctx) => {
        ctx.fillStyle = '#b9b6ae';
        ctx.fillRect(0, 0, S, S);
        speckle(ctx, S, S, random, 30000, ['#a7a49c', '#c9c6bd', '#9a978f', '#d3d0c8'], 2);
        ctx.strokeStyle = 'rgba(70,68,64,0.55)';
        ctx.lineWidth = 3;
        for (let i = 0; i <= joint; i++) {
            ctx.beginPath();
            ctx.moveTo((i * S) / joint, 0);
            ctx.lineTo((i * S) / joint, S);
            ctx.stroke();
        }
    }));
}

export function stuccoTexture(color = '#efe2c6', seed = 21) {
    const random = rng(seed);
    const S = 256;

    return texture(canvas(S, S, (ctx) => {
        ctx.fillStyle = color;
        ctx.fillRect(0, 0, S, S);
        speckle(ctx, S, S, random, 14000, ['rgba(0,0,0,0.6)', 'rgba(255,255,255,0.8)'], 1.6, [0.04, 0.12]);
        // Escurrimientos suaves de lluvia.
        for (let i = 0; i < 14; i++) {
            const x = random() * S;
            const g = ctx.createLinearGradient(0, 0, 0, S);
            g.addColorStop(0, 'rgba(60,50,40,0.06)');
            g.addColorStop(1, 'rgba(60,50,40,0)');
            ctx.fillStyle = g;
            ctx.fillRect(x, 0, 2 + random() * 5, S * (0.3 + random() * 0.6));
        }
    }));
}

export function roofTileTexture() {
    const random = rng(31);
    const W = 512;
    const H = 512;

    return texture(canvas(W, H, (ctx) => {
        ctx.fillStyle = '#7d3a22';
        ctx.fillRect(0, 0, W, H);
        const rows = 16;
        const cols = 12;
        const rh = H / rows;
        const cw = W / cols;
        for (let r = 0; r < rows; r++) {
            for (let c = 0; c < cols; c++) {
                const x = c * cw + (r % 2 ? cw / 2 : 0);
                const y = r * rh;
                const g = ctx.createLinearGradient(x, 0, x + cw, 0);
                const tone = 150 + random() * 40;
                g.addColorStop(0, `rgb(${tone * 0.62},${tone * 0.27},${tone * 0.14})`);
                g.addColorStop(0.5, `rgb(${tone},${tone * 0.48},${tone * 0.27})`);
                g.addColorStop(1, `rgb(${tone * 0.55},${tone * 0.24},${tone * 0.13})`);
                ctx.fillStyle = g;
                ctx.fillRect(x + 1, y + 1, cw - 2, rh - 1);
                ctx.fillStyle = 'rgba(30,10,5,0.45)';
                ctx.fillRect(x, y + rh - 3, cw, 3);
            }
        }
        speckle(ctx, W, H, random, 8000, ['#2a140c', '#c98a5a'], 1.5, [0.1, 0.3]);
    }));
}

export function corrugatedTexture(color = '#6f7f8f') {
    const S = 256;
    const random = rng(41);

    return texture(canvas(S, S, (ctx) => {
        for (let x = 0; x < S; x += 8) {
            const g = ctx.createLinearGradient(x, 0, x + 8, 0);
            g.addColorStop(0, 'rgba(0,0,0,0.25)');
            g.addColorStop(0.5, 'rgba(255,255,255,0.18)');
            g.addColorStop(1, 'rgba(0,0,0,0.25)');
            ctx.fillStyle = color;
            ctx.fillRect(x, 0, 8, S);
            ctx.fillStyle = g;
            ctx.fillRect(x, 0, 8, S);
        }
        speckle(ctx, S, S, random, 3000, ['#3b2a1e', '#ffffff'], 1.4, [0.04, 0.15]);
    }));
}

export function rollerDoorTexture() {
    const S = 256;

    return texture(canvas(S, S, (ctx) => {
        for (let y = 0; y < S; y += 10) {
            const g = ctx.createLinearGradient(0, y, 0, y + 10);
            g.addColorStop(0, '#c9ccd0');
            g.addColorStop(0.5, '#9da2a8');
            g.addColorStop(1, '#6e737a');
            ctx.fillStyle = g;
            ctx.fillRect(0, y, S, 10);
        }
    }));
}

export function woodTexture(base = '#6b3f22') {
    const random = rng(51);
    const S = 256;

    return texture(canvas(S, S * 2, (ctx, w, h) => {
        ctx.fillStyle = base;
        ctx.fillRect(0, 0, w, h);
        for (let i = 0; i < 90; i++) {
            ctx.strokeStyle = random() > 0.5 ? 'rgba(40,20,8,0.35)' : 'rgba(150,95,55,0.25)';
            ctx.lineWidth = 0.6 + random() * 2;
            ctx.beginPath();
            let x = random() * w;
            ctx.moveTo(x, 0);
            for (let y = 0; y < h; y += 16) {
                x += (random() - 0.5) * 3;
                ctx.lineTo(x, y);
            }
            ctx.stroke();
        }
        // Tableros de la puerta.
        ctx.strokeStyle = 'rgba(25,12,5,0.55)';
        ctx.lineWidth = 6;
        ctx.strokeRect(w * 0.14, h * 0.07, w * 0.72, h * 0.38);
        ctx.strokeRect(w * 0.14, h * 0.53, w * 0.72, h * 0.4);
    }));
}

/** Cartón corrugado con cinta canela y etiqueta de envío. */
export function cardboardTexture(withLabel = true) {
    const random = rng(61);
    const S = 256;

    return texture(canvas(S, S, (ctx) => {
        ctx.fillStyle = '#b98a57';
        ctx.fillRect(0, 0, S, S);
        speckle(ctx, S, S, random, 6000, ['#a2764a', '#c99e6b', '#8f673f'], 1.6, [0.15, 0.4]);
        ctx.fillStyle = 'rgba(200,160,110,0.85)';
        ctx.fillRect(S * 0.42, 0, S * 0.16, S);
        ctx.fillStyle = 'rgba(255,255,255,0.18)';
        ctx.fillRect(S * 0.44, 0, S * 0.03, S);
        if (withLabel) {
            ctx.fillStyle = '#f7f5ef';
            ctx.fillRect(S * 0.08, S * 0.62, S * 0.3, S * 0.26);
            ctx.fillStyle = '#222';
            for (let i = 0; i < 4; i++) {
                ctx.fillRect(S * 0.1, S * (0.66 + i * 0.05), S * (0.12 + random() * 0.12), 3);
            }
            for (let x = 0; x < 20; x++) {
                ctx.fillRect(S * 0.27 + x * 1.8, S * 0.67, random() > 0.5 ? 1 : 2, 22);
            }
        }
    }));
}

/** Rótulo de la marca para el costado de la camioneta (con transparencia). */
export function truckDecalTexture() {
    const W = 1024;
    const H = 512;

    return texture(canvas(W, H, (ctx) => {
        ctx.clearRect(0, 0, W, H);
        // Franja de la marca con corte diagonal.
        ctx.fillStyle = BRAND;
        ctx.beginPath();
        ctx.moveTo(0, H * 0.7);
        ctx.lineTo(W, H * 0.55);
        ctx.lineTo(W, H * 0.68);
        ctx.lineTo(0, H * 0.83);
        ctx.closePath();
        ctx.fill();
        ctx.fillStyle = '#1d1f22';
        ctx.beginPath();
        ctx.moveTo(0, H * 0.86);
        ctx.lineTo(W, H * 0.71);
        ctx.lineTo(W, H * 0.75);
        ctx.lineTo(0, H * 0.9);
        ctx.closePath();
        ctx.fill();

        ctx.fillStyle = '#1d1f22';
        ctx.font = '900 190px system-ui, "Segoe UI", Arial, sans-serif';
        ctx.textBaseline = 'alphabetic';
        ctx.fillText('IFIX', W * 0.06, H * 0.46);
        ctx.fillStyle = '#4a4d52';
        ctx.font = '700 46px system-ui, "Segoe UI", Arial, sans-serif';
        ctx.fillText('Envíos a todo México', W * 0.065, H * 0.585);
    }), { repeat: [1, 1], anisotropy: 8 });
}

export function signTexture(text, sub) {
    const W = 1024;
    const H = 256;

    return texture(canvas(W, H, (ctx) => {
        const g = ctx.createLinearGradient(0, 0, 0, H);
        g.addColorStop(0, '#24272b');
        g.addColorStop(1, '#16181b');
        ctx.fillStyle = g;
        ctx.fillRect(0, 0, W, H);
        ctx.fillStyle = BRAND;
        ctx.fillRect(0, H - 18, W, 18);
        ctx.font = '900 150px system-ui, "Segoe UI", Arial, sans-serif';
        ctx.fillStyle = BRAND;
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillText(text, W * 0.36, H * 0.48);
        ctx.font = '700 48px system-ui, "Segoe UI", Arial, sans-serif';
        ctx.fillStyle = '#e9e9e9';
        ctx.fillText(sub, W * 0.74, H * 0.5);
    }));
}

export function houseNumberTexture(n) {
    return texture(canvas(128, 64, (ctx) => {
        ctx.fillStyle = '#1e5f8c';
        ctx.fillRect(0, 0, 128, 64);
        ctx.strokeStyle = '#f2f2f2';
        ctx.lineWidth = 4;
        ctx.strokeRect(4, 4, 120, 56);
        ctx.fillStyle = '#f2f2f2';
        ctx.font = '800 40px system-ui, Arial, sans-serif';
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillText(String(n), 64, 34);
    }));
}

/** Cielo de fondo: degradado de día o de noche con estrellas. */
export function skyTexture(night) {
    const random = rng(night ? 71 : 72);
    const W = 64;
    const H = 512;

    const c = canvas(night ? 1024 : W, H, (ctx, w, h) => {
        const g = ctx.createLinearGradient(0, 0, 0, h);
        if (night) {
            g.addColorStop(0, '#050913');
            g.addColorStop(0.55, '#111b33');
            g.addColorStop(0.85, '#283a5c');
            g.addColorStop(1, '#3d4a66');
        } else {
            g.addColorStop(0, '#5d9ad8');
            g.addColorStop(0.55, '#9cc7ec');
            g.addColorStop(0.85, '#d5e8f4');
            g.addColorStop(1, '#efe9dc');
        }
        ctx.fillStyle = g;
        ctx.fillRect(0, 0, w, h);
        if (night) {
            for (let i = 0; i < 420; i++) {
                const y = random() * h * 0.7;
                ctx.globalAlpha = (0.25 + random() * 0.75) * (1 - y / (h * 0.7));
                ctx.fillStyle = '#ffffff';
                const s = random() > 0.96 ? 2 : 1;
                ctx.fillRect(random() * w, y, s, s);
            }
            ctx.globalAlpha = 1;
        }
    });

    const t = new THREE.CanvasTexture(c);
    t.colorSpace = THREE.SRGBColorSpace;

    return t;
}

/** Follaje: manchas de hojas claras y huecos oscuros. */
export function foliageTexture() {
    const random = rng(81);
    const S = 256;

    return texture(canvas(S, S, (ctx) => {
        ctx.fillStyle = '#8f8f8f';
        ctx.fillRect(0, 0, S, S);
        for (let i = 0; i < 2600; i++) {
            const x = random() * S;
            const y = random() * S;
            const r = 2 + random() * 5;
            const v = random() > 0.55 ? 210 + random() * 45 : 40 + random() * 60;
            ctx.fillStyle = `rgba(${v},${v},${v},0.55)`;
            ctx.beginPath();
            ctx.ellipse(x, y, r, r * 0.6, random() * Math.PI, 0, Math.PI * 2);
            ctx.fill();
        }
    }), { repeat: [3, 3] });
}

/** Sombra de contacto: degradado radial suave para pegar objetos al piso. */
export function contactShadowTexture() {
    const S = 128;
    const t = new THREE.CanvasTexture(canvas(S, S, (ctx) => {
        const g = ctx.createRadialGradient(S / 2, S / 2, 0, S / 2, S / 2, S / 2);
        g.addColorStop(0, 'rgba(0,0,0,0.85)');
        g.addColorStop(0.55, 'rgba(0,0,0,0.45)');
        g.addColorStop(1, 'rgba(0,0,0,0)');
        ctx.fillStyle = g;
        ctx.fillRect(0, 0, S, S);
    }));

    return t;
}

export function cloudTexture(seed) {
    const random = rng(seed);
    const S = 256;

    return texture(canvas(S, S / 2, (ctx, w, h) => {
        for (let i = 0; i < 26; i++) {
            const x = w * (0.15 + random() * 0.7);
            const y = h * (0.45 + (random() - 0.5) * 0.35);
            const r = 18 + random() * 34;
            const g = ctx.createRadialGradient(x, y, 0, x, y, r);
            g.addColorStop(0, 'rgba(255,255,255,0.55)');
            g.addColorStop(1, 'rgba(255,255,255,0)');
            ctx.fillStyle = g;
            ctx.fillRect(x - r, y - r, r * 2, r * 2);
        }
    }), { repeat: [1, 1] });
}
