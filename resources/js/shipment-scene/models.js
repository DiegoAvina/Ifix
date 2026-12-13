/**
 * Modelos procedurales de la escena de envío: camioneta de reparto con
 * caja seca, repartidor articulado, casa del cliente, bodega IFIX y el
 * entorno (árboles, postes, casas del fondo, cerros). Unidades: metros.
 *
 * Todo mira hacia +x (camioneta) o +z (personas y edificios).
 */
import * as THREE from 'three';
import { RoundedBoxGeometry } from 'three/addons/geometries/RoundedBoxGeometry.js';
import * as T from './textures.js';

const BRAND = 0xf5a623;

function mesh(geometry, material, x = 0, y = 0, z = 0, cast = true) {
    const m = new THREE.Mesh(geometry, material);
    m.position.set(x, y, z);
    m.castShadow = cast;
    m.receiveShadow = true;

    return m;
}

const rbox = (w, h, d, r = 0.03, s = 2) => new RoundedBoxGeometry(w, h, d, s, Math.min(r, w / 2, h / 2, d / 2));

/* ------------------------------------------------------------------ */
/* Materiales compartidos                                              */
/* ------------------------------------------------------------------ */

export function createMaterials() {
    const std = (p) => new THREE.MeshStandardMaterial(p);
    const phys = (p) => new THREE.MeshPhysicalMaterial(p);

    const road = T.roadTextures(8);
    const grass = T.grassTextures();
    const signMap = T.signTexture('IFIX', 'Detallado automotriz');
    const foliage = T.foliageTexture();

    return {
        // Camioneta
        paintBrand: phys({ color: 0xec8a0c, roughness: 0.32, metalness: 0.15, clearcoat: 1, clearcoatRoughness: 0.08 }),
        paintWhite: phys({ color: 0xf4f4f1, roughness: 0.38, metalness: 0.05, clearcoat: 0.7, clearcoatRoughness: 0.15 }),
        plywood: std({ map: T.woodTexture('#b08a5a'), roughness: 0.85 }),
        chassis: std({ color: 0x1d1f22, roughness: 0.7, metalness: 0.4 }),
        plastic: std({ color: 0x23262a, roughness: 0.6 }),
        chrome: std({ color: 0xdfe3e8, roughness: 0.12, metalness: 1 }),
        rubber: std({ color: 0x151617, roughness: 0.92 }),
        rim: std({ color: 0xb9bec4, roughness: 0.28, metalness: 0.85 }),
        glass: phys({ color: 0x0d1620, roughness: 0.04, metalness: 0.1, clearcoat: 1, side: THREE.DoubleSide, envMapIntensity: 1.6 }),
        headlight: std({ color: 0xfafcff, emissive: 0xfff3d6, emissiveIntensity: 0.15, roughness: 0.05, metalness: 0.3 }),
        taillight: std({ color: 0x8a0d0d, emissive: 0xff1a1a, emissiveIntensity: 0.25, roughness: 0.2 }),
        signal: std({ color: 0x8a5a0d, emissive: 0xffa21a, emissiveIntensity: 0, roughness: 0.2 }),
        decal: std({ map: T.truckDecalTexture(), transparent: true, roughness: 0.4, polygonOffset: true, polygonOffsetFactor: -2 }),
        wellShadow: std({ color: 0x050505, roughness: 1, side: THREE.DoubleSide }),

        // Repartidor
        skin: std({ color: 0xb97a56, roughness: 0.62 }),
        shirt: std({ color: BRAND, roughness: 0.82 }),
        shirtDark: std({ color: 0x23272d, roughness: 0.85 }),
        pants: std({ color: 0x2b3442, roughness: 0.88 }),
        shoes: std({ color: 0x18191b, roughness: 0.5 }),
        hair: std({ color: 0x1c1410, roughness: 0.9 }),
        eye: std({ color: 0x111111, roughness: 0.2 }),

        // Cajas
        cardboard: std({ map: T.cardboardTexture(true), roughness: 0.92 }),
        cardboardPlain: std({ map: T.cardboardTexture(false), roughness: 0.92 }),

        // Edificios
        stucco: std({ map: T.stuccoTexture('#efe2c6', 21), roughness: 0.95 }),
        stuccoTrim: std({ map: T.stuccoTexture('#c9603a', 22), roughness: 0.95 }),
        roof: std({ map: T.roofTileTexture(), roughness: 0.8 }),
        door: std({ map: T.woodTexture('#6b3f22'), roughness: 0.6 }),
        frame: std({ color: 0xf2efe8, roughness: 0.5 }),
        windowGlass: phys({ color: 0x1b2633, roughness: 0.05, metalness: 0.1, emissive: 0xffb45e, emissiveIntensity: 0, envMapIntensity: 1.4 }),
        interior: std({ color: 0x2a1d14, emissive: 0xffa652, emissiveIntensity: 0, roughness: 1 }),
        corrugated: std({ map: T.corrugatedTexture('#6f7f8f'), roughness: 0.45, metalness: 0.6 }),
        roller: std({ map: T.rollerDoorTexture(), roughness: 0.4, metalness: 0.7 }),
        sign: std({ map: signMap, emissive: 0xffffff, emissiveMap: signMap, emissiveIntensity: 0.05, roughness: 0.5 }),
        darkInside: std({ color: 0x0c0d0f, roughness: 1 }),
        metal: std({ color: 0x3a3f45, roughness: 0.45, metalness: 0.8 }),
        pallet: std({ map: T.woodTexture('#a27c4e'), roughness: 0.9 }),
        bulb: std({ color: 0xfff6dd, emissive: 0xffd9a0, emissiveIntensity: 0, roughness: 0.3 }),

        // Suelo
        road: std({ map: road.map, roughnessMap: road.roughnessMap, roughness: 1, metalness: 0 }),
        grass: std({ map: grass.map, roughnessMap: grass.roughnessMap, roughness: 1 }),
        sidewalk: std({ map: T.concreteTexture(9, 4), roughness: 0.92 }),
        curb: std({ color: 0xc8c5bc, roughness: 0.9 }),
        pavers: std({ map: T.concreteTexture(12, 6), color: 0xd9b48f, roughness: 0.9 }),

        // Vegetación
        trunk: std({ color: 0x5b4030, roughness: 0.95 }),
        leaves: [0x3f6f2a, 0x4d7f31, 0x35602a, 0x5b8a36].map((c) => std({ color: c, map: foliage, roughness: 0.88 })),
        hedge: std({ color: 0x3a6526, map: foliage, roughness: 0.95 }),
        contact: new THREE.MeshBasicMaterial({ map: T.contactShadowTexture(), transparent: true, depthWrite: false, opacity: 0.55, polygonOffset: true, polygonOffsetFactor: -4 }),
        flowers: [0xe94e77, 0xf7d44c, 0xffffff, 0xc04bd9].map((c) => std({ color: c, roughness: 0.7 })),
        hills: std({ color: 0x6d8a55, roughness: 1, flatShading: true }),
        cone: std({ color: 0xff6a13, roughness: 0.6 }),
        warning: std({ color: 0xe0261b, emissive: 0xff2a1a, emissiveIntensity: 0.3, roughness: 0.4 }),
    };
}

/* ------------------------------------------------------------------ */
/* Camioneta de reparto                                                */
/* ------------------------------------------------------------------ */

function createWheel(M, side) {
    const wheel = new THREE.Group();
    const spin = new THREE.Group();
    wheel.add(spin);

    // Llanta con costado redondeado (torno).
    const profile = [
        [0.29, -0.17], [0.42, -0.17], [0.465, -0.14], [0.48, -0.09], [0.482, 0],
        [0.48, 0.09], [0.465, 0.14], [0.42, 0.17], [0.29, 0.17],
    ].map(([r, y]) => new THREE.Vector2(r, y));
    const tire = mesh(new THREE.LatheGeometry(profile, 40), M.rubber);
    tire.rotation.x = Math.PI / 2;
    spin.add(tire);

    const rim = mesh(new THREE.CylinderGeometry(0.3, 0.3, 0.3, 28), M.rim);
    rim.rotation.x = Math.PI / 2;
    spin.add(rim);

    const dish = mesh(new THREE.CylinderGeometry(0.27, 0.2, 0.05, 28), M.rim, 0, 0, 0.16);
    dish.rotation.x = Math.PI / 2;
    spin.add(dish);

    const hub = mesh(new THREE.CylinderGeometry(0.085, 0.1, 0.07, 18), M.chrome, 0, 0, 0.19);
    hub.rotation.x = Math.PI / 2;
    spin.add(hub);

    const holeGeo = new THREE.CylinderGeometry(0.045, 0.045, 0.02, 12);
    const nutGeo = new THREE.CylinderGeometry(0.018, 0.018, 0.04, 6);
    for (let i = 0; i < 6; i++) {
        const a = (i / 6) * Math.PI * 2;
        const hole = mesh(holeGeo, M.chassis, Math.cos(a) * 0.19, Math.sin(a) * 0.19, 0.19, false);
        hole.rotation.x = Math.PI / 2;
        spin.add(hole);
        const nut = mesh(nutGeo, M.chrome, Math.cos(a + 0.5) * 0.12, Math.sin(a + 0.5) * 0.12, 0.2, false);
        nut.rotation.x = Math.PI / 2;
        spin.add(nut);
    }

    if (side < 0) {
        wheel.rotation.y = Math.PI;
    }

    return { wheel, spin, sign: side < 0 ? 1 : -1 };
}

export function createTruck(M) {
    const group = new THREE.Group();
    const body = new THREE.Group();
    group.add(body);

    const R = 0.48;

    // Chasis y defensas.
    body.add(mesh(new THREE.BoxGeometry(6.0, 0.26, 1.6), M.chassis, 0, 0.62, 0));
    body.add(mesh(rbox(0.22, 0.26, 2.22, 0.07), M.plastic, 3.12, 0.86, 0));
    body.add(mesh(rbox(0.18, 0.2, 2.1, 0.05), M.plastic, -3.08, 0.66, 0));
    // Escalón trasero.
    body.add(mesh(new THREE.BoxGeometry(0.3, 0.05, 1.2), M.chrome, -3.15, 0.5, 0));

    // --- Caja seca, hueca para ver la carga con las puertas abiertas ---
    const cargo = new THREE.Group();
    cargo.position.x = -0.85;
    body.add(cargo);

    const L = 4.3;
    const H = 2.25;
    const W = 2.3;
    const t = 0.06;
    const y0 = 0.76;

    cargo.add(mesh(new THREE.BoxGeometry(L, t, W - 0.02), M.plywood, 0, y0 + t / 2, 0));
    cargo.add(mesh(rbox(L + 0.02, 0.08, W + 0.02, 0.035), M.paintWhite, 0, y0 + H, 0));
    for (const s of [1, -1]) {
        cargo.add(mesh(rbox(L, H, t, 0.025), M.paintWhite, 0, y0 + H / 2, s * (W / 2 - t / 2)));
        cargo.add(mesh(new THREE.BoxGeometry(L - 0.1, H - 0.1, 0.01), M.plywood, 0.02, y0 + H / 2, s * (W / 2 - t - 0.006), false));
        // Poste trasero.
        cargo.add(mesh(new THREE.BoxGeometry(0.1, H, 0.1), M.paintWhite, -L / 2 + 0.05, y0 + H / 2, s * (W / 2 - 0.05)));
        // Rótulo.
        const decal = mesh(new THREE.PlaneGeometry(L - 0.2, H - 0.25), M.decal, 0, y0 + H / 2, s * (W / 2 + 0.004), false);
        decal.castShadow = false;
        if (s < 0) {
            decal.rotation.y = Math.PI;
        }
        cargo.add(decal);
        // Faldón inferior.
        cargo.add(mesh(new THREE.BoxGeometry(L - 0.2, 0.1, 0.04), M.plastic, 0, y0 - 0.02, s * (W / 2 - 0.03)));
    }
    cargo.add(mesh(rbox(t, H, W, 0.025), M.paintWhite, L / 2 - t / 2, y0 + H / 2, 0));
    cargo.add(mesh(new THREE.BoxGeometry(0.12, 0.12, W), M.paintWhite, -L / 2 + 0.06, y0 + H - 0.06, 0));
    cargo.add(mesh(new THREE.BoxGeometry(0.1, 0.12, W), M.chassis, -L / 2 + 0.05, y0 + 0.06, 0));

    // Carga apilada al frente de la caja.
    const loadGeo = [rbox(0.55, 0.45, 0.6, 0.02), rbox(0.45, 0.35, 0.45, 0.02), rbox(0.7, 0.5, 0.5, 0.02)];
    const random = T.rng(90);
    for (let i = 0; i < 14; i++) {
        const g = loadGeo[i % 3];
        const p = g.parameters;
        const row = Math.floor(i / 5);
        const col = i % 5;
        const b = mesh(g, i % 2 ? M.cardboard : M.cardboardPlain,
            L / 2 - 0.45 - row * 0.65 - random() * 0.05,
            y0 + t + p.height / 2 + (col > 2 ? 0.5 : 0),
            -0.8 + (col % 3) * 0.75 + (random() - 0.5) * 0.08);
        b.rotation.y = (random() - 0.5) * 0.12;
        cargo.add(b);
    }

    // --- Puertas traseras abatibles ---
    const doors = [];
    for (const s of [1, -1]) {
        const hinge = new THREE.Group();
        hinge.position.set(-0.85 - L / 2 - 0.03, y0 + H / 2, s * (W / 2 - 0.01));
        const door = mesh(rbox(0.05, H - 0.08, W / 2 - 0.02, 0.02), M.paintWhite, -0.01, 0, -s * (W / 4));
        hinge.add(door);
        const handle = mesh(new THREE.BoxGeometry(0.04, 0.9, 0.04), M.chrome, -0.05, -0.1, -s * (W / 2 - 0.15));
        hinge.add(handle);
        for (const hy of [0.8, 0, -0.8]) {
            hinge.add(mesh(new THREE.BoxGeometry(0.05, 0.08, 0.12), M.chrome, -0.04, hy, -s * 0.04));
        }
        body.add(hinge);
        doors.push({ hinge, s });
    }

    // --- Cabina con perfil extruido (cofre, parabrisas inclinado, techo) ---
    const shape = new THREE.Shape();
    shape.moveTo(1.3, 0.78);
    shape.lineTo(2.98, 0.78);
    shape.quadraticCurveTo(3.1, 0.8, 3.1, 1.0);
    shape.lineTo(3.08, 1.45);
    shape.quadraticCurveTo(3.06, 1.62, 2.88, 1.66);
    shape.lineTo(2.6, 1.72);
    shape.lineTo(2.12, 2.48);
    shape.quadraticCurveTo(2.06, 2.58, 1.95, 2.58);
    shape.lineTo(1.3, 2.58);
    shape.lineTo(1.3, 0.78);
    const cabGeo = new THREE.ExtrudeGeometry(shape, {
        depth: 2.1, bevelEnabled: true, bevelThickness: 0.05, bevelSize: 0.05, bevelSegments: 4, curveSegments: 10,
    });
    cabGeo.translate(0, 0, -1.05);
    body.add(mesh(cabGeo, M.paintBrand));

    // Parabrisas.
    const ws = new THREE.Vector2(-0.48, 0.76);
    const wsLen = ws.length();
    const n = new THREE.Vector2(0.76, 0.48).normalize();
    const windshield = mesh(new THREE.BoxGeometry(wsLen - 0.1, 0.02, 1.96), M.glass, 2.36 + n.x * 0.06, 2.1 + n.y * 0.06, 0, false);
    windshield.rotation.z = Math.atan2(ws.y, ws.x);
    body.add(windshield);
    const wiperGeo = new THREE.BoxGeometry(0.02, 0.02, 0.7);
    for (const z of [-0.45, 0.35]) {
        const wiper = mesh(wiperGeo, M.plastic, 2.6, 1.78, z, false);
        wiper.rotation.y = 0.5;
        body.add(wiper);
    }

    // Ventanas laterales con su marco de hule.
    const win = new THREE.Shape();
    win.moveTo(1.45, 1.8);
    win.lineTo(2.43, 1.8);
    win.lineTo(2.04, 2.42);
    win.lineTo(1.45, 2.42);
    win.lineTo(1.45, 1.8);
    const winGeo = new THREE.ShapeGeometry(win);
    const frame = new THREE.Shape();
    frame.moveTo(1.4, 1.75);
    frame.lineTo(2.5, 1.75);
    frame.lineTo(2.08, 2.47);
    frame.lineTo(1.4, 2.47);
    frame.lineTo(1.4, 1.75);
    const frameGeo = new THREE.ShapeGeometry(frame);
    for (const s of [1, -1]) {
        body.add(mesh(frameGeo, M.wellShadow, 0, 0, s * 1.103, false));
        body.add(mesh(winGeo, M.glass, 0, 0, s * 1.108, false));
        // Puerta: costuras y manija.
        body.add(mesh(new THREE.BoxGeometry(0.012, 0.95, 0.01), M.plastic, 2.52, 1.25, s * 1.103, false));
        body.add(mesh(new THREE.BoxGeometry(0.012, 1.65, 0.01), M.plastic, 1.36, 1.6, s * 1.103, false));
        body.add(mesh(rbox(0.18, 0.04, 0.04, 0.015), M.chrome, 1.62, 1.6, s * 1.115, false));
        // Espejos.
        body.add(mesh(new THREE.BoxGeometry(0.05, 0.05, 0.24), M.plastic, 2.48, 1.98, s * 1.2, false));
        body.add(mesh(rbox(0.08, 0.34, 0.15, 0.03), M.plastic, 2.48, 2.0, s * 1.36));
        // Faros, direccionales y calaveras.
        body.add(mesh(rbox(0.06, 0.18, 0.4, 0.03), M.headlight, 3.1, 1.36, s * 0.74, false));
        body.add(mesh(rbox(0.05, 0.1, 0.16, 0.02), M.signal, 3.08, 1.36, s * 1.0, false));
        body.add(mesh(rbox(0.05, 0.34, 0.16, 0.02), M.taillight, -3.06, 1.02, s * 1.04, false));
        body.add(mesh(rbox(0.05, 0.14, 0.16, 0.02), M.signal, -3.06, 1.32, s * 1.04, false));
        body.add(mesh(rbox(0.12, 0.1, 0.06, 0.02), M.signal, 1.9, 1.1, s * 1.115, false));
    }

    // Parrilla y emblema.
    body.add(mesh(rbox(0.05, 0.34, 1.2, 0.03), M.plastic, 3.1, 1.16, 0, false));
    for (let i = 0; i < 4; i++) {
        body.add(mesh(new THREE.BoxGeometry(0.02, 0.025, 1.18), M.chrome, 3.135, 1.03 + i * 0.085, 0, false));
    }
    body.add(mesh(new THREE.BoxGeometry(0.02, 0.18, 0.4), new THREE.MeshStandardMaterial({ color: 0xf8f8f8, roughness: 0.5 }), 3.24, 0.86, 0, false));

    // --- Ruedas con pasos de rueda ---
    const wheels = [];
    const archGeo = new THREE.TorusGeometry(0.57, 0.05, 8, 28, Math.PI);
    const wellGeo = new THREE.CircleGeometry(0.56, 28, 0, Math.PI);
    for (const x of [2.15, -1.9]) {
        for (const s of [1, -1]) {
            const w = createWheel(M, s);
            w.wheel.position.set(x, R, s * 1.0);
            group.add(w.wheel);
            wheels.push(w);

            body.add(mesh(wellGeo, M.wellShadow, x, R + 0.02, s * 1.14, false));
            body.add(mesh(archGeo, M.plastic, x, R + 0.02, s * 1.15, false));
        }
    }

    // Luces reales de los faros (de noche).
    const spots = [];
    for (const s of [1, -1]) {
        const spot = new THREE.SpotLight(0xfff1d6, 0, 32, 0.45, 0.6, 1.2);
        spot.position.set(3.15, 1.36, s * 0.74);
        spot.target.position.set(16, 0, s * 0.6);
        group.add(spot, spot.target);
        spots.push(spot);
    }
    const tailGlow = new THREE.PointLight(0xff2010, 0, 4, 2);
    tailGlow.position.set(-3.4, 1.0, 0);
    group.add(tailGlow);

    // Triángulo de emergencia (se coloca detrás cuando hay revisión).
    const triangle = createWarningTriangle(M);
    triangle.position.set(-6.5, 0, 0);
    triangle.rotation.y = -Math.PI / 2;
    triangle.visible = false;
    group.add(triangle);

    let distance = 0;
    let doorOpen = 0;
    let doorTarget = 0;
    let hazard = false;
    let braking = 0;
    let night = 0;

    return {
        group,
        get doorOpen() { return doorOpen; },
        setDoors(open, immediate = false) {
            doorTarget = open ? 1 : 0;
            if (immediate) {
                doorOpen = doorTarget;
            }
        },
        setHazard(on) {
            hazard = on;
            triangle.visible = on;
        },
        setNight(n) {
            night = n;
        },
        update(dt, speed, accel, time) {
            distance += speed * dt;
            for (const w of wheels) {
                w.spin.rotation.z = w.sign * (distance / R);
            }

            // Suspensión: vibración del camino y cabeceo al frenar o acelerar.
            const rough = Math.min(1, speed / 8);
            body.position.y = Math.sin(time * 17) * 0.006 * rough + Math.sin(time * 5.3) * 0.008 * rough;
            const pitch = THREE.MathUtils.clamp(-accel * 0.006, -0.025, 0.025);
            body.rotation.z += (pitch - body.rotation.z) * Math.min(1, dt * 4);
            body.position.x = 0;

            doorOpen += (doorTarget - doorOpen) * Math.min(1, dt * 2.2);
            const eased = doorOpen * doorOpen * (3 - 2 * doorOpen);
            for (const d of doors) {
                d.hinge.rotation.y = d.s * eased * 2.55;
            }

            braking += ((accel < -0.4 ? 1 : 0) - braking) * Math.min(1, dt * 8);
            const blink = hazard && Math.sin(time * 7) > 0 ? 1 : 0;
            M.signal.emissiveIntensity = blink * 3.2;
            M.taillight.emissiveIntensity = 0.25 + night * 1.2 + braking * 2.4;
            M.headlight.emissiveIntensity = 0.15 + night * 3.5;
            for (const spot of spots) {
                spot.intensity = night * 60;
            }
            tailGlow.intensity = (night * 0.6 + braking * 1.2) * 2;
        },
    };
}

export function createWarningTriangle(M) {
    const g = new THREE.Group();
    const tri = new THREE.Shape();
    tri.moveTo(-0.22, 0);
    tri.lineTo(0.22, 0);
    tri.lineTo(0, 0.38);
    tri.lineTo(-0.22, 0);
    const hole = new THREE.Path();
    hole.moveTo(-0.13, 0.05);
    hole.lineTo(0, 0.27);
    hole.lineTo(0.13, 0.05);
    hole.lineTo(-0.13, 0.05);
    tri.holes.push(hole);
    const m = mesh(new THREE.ExtrudeGeometry(tri, { depth: 0.02, bevelEnabled: false }), M.warning, 0, 0.04, 0);
    m.rotation.x = -0.15;
    g.add(m);
    g.add(mesh(new THREE.BoxGeometry(0.3, 0.02, 0.12), M.plastic, 0, 0.01, 0.04));

    return g;
}

/* ------------------------------------------------------------------ */
/* Repartidor articulado                                               */
/* ------------------------------------------------------------------ */

export function createCourier(M) {
    const group = new THREE.Group();
    const root = new THREE.Group();
    group.add(root);

    const HIP_Y = 0.98;
    const hips = new THREE.Group();
    hips.position.y = HIP_Y;
    root.add(hips);

    // Pelvis y cinturón.
    hips.add(mesh(rbox(0.34, 0.2, 0.22, 0.07), M.pants, 0, 0, 0));
    hips.add(mesh(new THREE.BoxGeometry(0.35, 0.05, 0.225), M.shirtDark, 0, 0.09, 0));
    hips.add(mesh(new THREE.BoxGeometry(0.07, 0.045, 0.02), M.chrome, 0, 0.09, 0.115, false));

    // Torso (polo de la marca con franja oscura en hombros).
    const torso = new THREE.Group();
    torso.position.y = 0.1;
    hips.add(torso);
    const chest = mesh(new THREE.CapsuleGeometry(0.17, 0.3, 6, 16), M.shirt, 0, 0.28, 0);
    chest.scale.set(1.18, 1, 0.72);
    torso.add(chest);
    const yoke = mesh(new THREE.CapsuleGeometry(0.172, 0.02, 6, 16), M.shirtDark, 0, 0.47, 0);
    yoke.scale.set(1.2, 0.7, 0.74);
    torso.add(yoke);
    torso.add(mesh(new THREE.TorusGeometry(0.075, 0.02, 6, 16), M.shirtDark, 0, 0.56, 0.0, false).rotateX(Math.PI / 2));
    // Gafete.
    torso.add(mesh(new THREE.BoxGeometry(0.07, 0.09, 0.01), M.frame, 0.08, 0.34, 0.13, false));

    // Cuello y cabeza.
    torso.add(mesh(new THREE.CylinderGeometry(0.055, 0.06, 0.1, 12), M.skin, 0, 0.6, 0));
    const head = new THREE.Group();
    head.position.y = 0.76;
    torso.add(head);
    const skull = mesh(new THREE.SphereGeometry(0.115, 24, 18), M.skin);
    skull.scale.set(0.92, 1.1, 1);
    head.add(skull);
    head.add(mesh(new THREE.SphereGeometry(0.03, 10, 8), M.skin, 0, -0.01, 0.115, false));
    for (const s of [1, -1]) {
        head.add(mesh(new THREE.SphereGeometry(0.03, 10, 8), M.skin, s * 0.105, 0, -0.005, false).translateZ(0));
        head.add(mesh(new THREE.SphereGeometry(0.013, 8, 6), M.eye, s * 0.04, 0.025, 0.1, false));
        head.add(mesh(new THREE.BoxGeometry(0.04, 0.008, 0.01), M.hair, s * 0.04, 0.05, 0.102, false));
    }
    const hair = mesh(new THREE.SphereGeometry(0.12, 20, 12, 0, Math.PI * 2, 0, Math.PI * 0.62), M.hair, 0, 0.0, -0.012);
    hair.scale.set(0.95, 1.05, 1);
    head.add(hair);
    // Gorra.
    const cap = mesh(new THREE.SphereGeometry(0.125, 22, 12, 0, Math.PI * 2, 0, Math.PI / 2), M.shirt, 0, 0.045, 0);
    cap.scale.set(0.96, 0.85, 1.02);
    head.add(cap);
    const visor = mesh(new THREE.CylinderGeometry(0.11, 0.11, 0.012, 20, 1, false, -Math.PI / 2, Math.PI), M.shirtDark, 0, 0.05, 0.07);
    visor.rotation.x = 0.12;
    head.add(visor);
    head.add(mesh(new THREE.SphereGeometry(0.014, 8, 6), M.shirtDark, 0, 0.152, 0, false));

    // Brazos: hombro → codo → mano.
    const arm = (s) => {
        const shoulder = new THREE.Group();
        shoulder.position.set(s * 0.235, 0.5, 0);
        torso.add(shoulder);
        shoulder.add(mesh(new THREE.SphereGeometry(0.07, 14, 10), M.shirt, 0, -0.02, 0));
        const sleeve = mesh(new THREE.CylinderGeometry(0.068, 0.062, 0.16, 14), M.shirt, 0, -0.09, 0);
        shoulder.add(sleeve);
        shoulder.add(mesh(new THREE.CapsuleGeometry(0.048, 0.18, 4, 12), M.skin, 0, -0.17, 0));
        const elbow = new THREE.Group();
        elbow.position.y = -0.29;
        shoulder.add(elbow);
        elbow.add(mesh(new THREE.CapsuleGeometry(0.043, 0.2, 4, 12), M.skin, 0, -0.13, 0));
        const hand = mesh(rbox(0.07, 0.1, 0.04, 0.02), M.skin, 0, -0.29, 0.005);
        elbow.add(hand);

        return { shoulder, elbow };
    };
    const armL = arm(1);
    const armR = arm(-1);

    // Piernas: cadera → rodilla → tobillo.
    const leg = (s) => {
        const hip = new THREE.Group();
        hip.position.set(s * 0.095, -0.06, 0);
        hips.add(hip);
        hip.add(mesh(new THREE.CapsuleGeometry(0.078, 0.3, 4, 14), M.pants, 0, -0.21, 0));
        const knee = new THREE.Group();
        knee.position.y = -0.44;
        hip.add(knee);
        knee.add(mesh(new THREE.CapsuleGeometry(0.065, 0.3, 4, 14), M.pants, 0, -0.2, 0));
        const ankle = new THREE.Group();
        ankle.position.y = -0.42;
        knee.add(ankle);
        ankle.add(mesh(rbox(0.11, 0.08, 0.27, 0.035), M.shoes, 0, -0.03, 0.05));
        ankle.add(mesh(new THREE.BoxGeometry(0.112, 0.015, 0.272), M.frame, 0, -0.065, 0.05, false));

        return { hip, knee, ankle };
    };
    const legL = leg(1);
    const legR = leg(-1);

    // Paquete en manos.
    const carried = mesh(rbox(0.42, 0.3, 0.34, 0.015), M.cardboard, 0, 1.08, 0.3);
    carried.visible = false;
    root.add(carried);

    let phase = 0;
    let walkAmt = 0;
    let carryAmt = 0;
    let waveAmt = 0;
    let time = 0;
    const lerp = THREE.MathUtils.lerp;

    return {
        group,
        carried,
        /**
         * @param {number} dt
         * @param {{ speed: number, carry: boolean, wave: boolean }} s
         */
        update(dt, s) {
            time += dt;
            const k = Math.min(1, dt * 6);
            walkAmt += ((s.speed > 0.05 ? 1 : 0) - walkAmt) * k;
            carryAmt += ((s.carry ? 1 : 0) - carryAmt) * k;
            waveAmt += ((s.wave ? 1 : 0) - waveAmt) * Math.min(1, dt * 4);
            carried.visible = carryAmt > 0.5;

            phase += dt * (s.speed > 0.05 ? s.speed * 4.6 : 0);
            const sn = Math.sin(phase);
            const w = walkAmt;

            // Piernas.
            legL.hip.rotation.x = -sn * 0.55 * w;
            legR.hip.rotation.x = sn * 0.55 * w;
            legL.knee.rotation.x = w * (0.08 + 0.75 * Math.max(0, Math.cos(phase)));
            legR.knee.rotation.x = w * (0.08 + 0.75 * Math.max(0, -Math.cos(phase)));
            legL.ankle.rotation.x = -legL.hip.rotation.x * 0.3 - legL.knee.rotation.x * 0.4;
            legR.ankle.rotation.x = -legR.hip.rotation.x * 0.3 - legR.knee.rotation.x * 0.4;

            // Cadera: rebote, balanceo y respiración en reposo.
            hips.position.y = HIP_Y - 0.035 * w * Math.abs(Math.cos(phase)) + 0.004 * Math.sin(time * 2) * (1 - w);
            hips.rotation.y = sn * 0.08 * w;
            torso.rotation.y = -sn * 0.12 * w * (1 - carryAmt);
            torso.rotation.x = 0.05 * w + 0.06 * carryAmt;
            head.rotation.y = -torso.rotation.y * 0.6 - hips.rotation.y * 0.5;
            head.rotation.x = -0.04 * carryAmt;

            // Brazos: balanceo al caminar ↔ cargando la caja ↔ saludando.
            const swingL = sn * 0.45 * w;
            const swingR = -sn * 0.45 * w;
            armL.shoulder.rotation.x = lerp(swingL, -1.05, carryAmt);
            armL.shoulder.rotation.z = lerp(0.06, -0.28, carryAmt);
            armL.elbow.rotation.x = lerp(-0.2 - 0.25 * w * Math.max(0, -sn), -0.7, carryAmt);

            const wave = Math.sin(time * 9) * 0.45;
            const rx = lerp(swingR, -1.05, carryAmt);
            const rz = lerp(-0.06, 0.28, carryAmt);
            armR.shoulder.rotation.x = lerp(rx, -0.25, waveAmt);
            armR.shoulder.rotation.z = lerp(rz, -2.55, waveAmt);
            armR.elbow.rotation.x = lerp(lerp(-0.2 - 0.25 * w * Math.max(0, sn), -0.7, carryAmt), -0.15, waveAmt);
            armR.elbow.rotation.z = waveAmt * (-0.35 + wave);

            carried.position.y = 1.08 + (hips.position.y - HIP_Y) * 0.9;
        },
    };
}

/* ------------------------------------------------------------------ */
/* Casa del cliente                                                    */
/* ------------------------------------------------------------------ */

export function createHouse(M) {
    const g = new THREE.Group();
    const W = 9;
    const D = 7;
    const H = 3.3;

    g.add(mesh(new THREE.BoxGeometry(W + 0.6, 0.3, D + 0.6), M.sidewalk, 0, 0.15, 0));
    const walls = mesh(new THREE.BoxGeometry(W, H, D), M.stucco, 0, 0.3 + H / 2, 0);
    g.add(walls);
    // Guardapolvo y cornisa de color.
    g.add(mesh(new THREE.BoxGeometry(W + 0.04, 0.45, D + 0.04), M.stuccoTrim, 0, 0.52, 0));
    g.add(mesh(new THREE.BoxGeometry(W + 0.12, 0.14, D + 0.12), M.frame, 0, 0.3 + H, 0));

    // Techo a dos aguas de teja.
    const rise = 2.1;
    const half = W / 2 + 0.45;
    const slope = Math.hypot(half, rise);
    const angle = Math.atan2(rise, half);
    for (const s of [1, -1]) {
        const roof = mesh(new THREE.BoxGeometry(slope, 0.16, D + 0.9), M.roof, s * half / 2, 0.3 + H + rise / 2 + 0.05, 0);
        roof.rotation.z = -s * angle;
        g.add(roof);
    }
    const ridge = mesh(new THREE.CylinderGeometry(0.12, 0.12, D + 0.95, 12), M.roof, 0, 0.3 + H + rise + 0.12, 0);
    ridge.rotation.x = Math.PI / 2;
    g.add(ridge);
    const gable = new THREE.Shape();
    gable.moveTo(-W / 2, 0);
    gable.lineTo(W / 2, 0);
    gable.lineTo(0, rise);
    gable.lineTo(-W / 2, 0);
    const gableGeo = new THREE.ExtrudeGeometry(gable, { depth: D - 0.2, bevelEnabled: false });
    g.add(mesh(gableGeo, M.stucco, 0, 0.3 + H, -(D - 0.2) / 2));
    // Chimenea.
    g.add(mesh(new THREE.BoxGeometry(0.6, 1.6, 0.6), M.stuccoTrim, -2.6, 0.3 + H + 1.4, -1.2));
    g.add(mesh(new THREE.BoxGeometry(0.72, 0.12, 0.72), M.frame, -2.6, 0.3 + H + 2.25, -1.2));

    const front = D / 2;

    // Puerta con bisagra (se abre al entregar).
    const doorX = 1.6;
    const doorW = 1.05;
    const doorH = 2.2;
    const inside = mesh(new THREE.BoxGeometry(doorW, doorH, 0.05), M.interior, doorX, 0.3 + doorH / 2, front - 0.02, false);
    g.add(inside);
    for (const s of [1, -1]) {
        g.add(mesh(new THREE.BoxGeometry(0.1, doorH + 0.1, 0.12), M.frame, doorX + s * (doorW / 2 + 0.05), 0.3 + doorH / 2, front + 0.02));
    }
    g.add(mesh(new THREE.BoxGeometry(doorW + 0.3, 0.12, 0.14), M.frame, doorX, 0.3 + doorH + 0.06, front + 0.02));
    const doorHinge = new THREE.Group();
    doorHinge.position.set(doorX - doorW / 2, 0.3 + doorH / 2, front + 0.02);
    const doorLeaf = mesh(rbox(doorW, doorH, 0.06, 0.015), M.door, doorW / 2, 0, 0);
    doorHinge.add(doorLeaf);
    doorHinge.add(mesh(new THREE.SphereGeometry(0.035, 10, 8), M.chrome, doorW - 0.12, -0.05, 0.05, false));
    g.add(doorHinge);
    // Escalón, tapete y número.
    g.add(mesh(new THREE.BoxGeometry(1.7, 0.16, 0.8), M.sidewalk, doorX, 0.08, front + 0.4));
    g.add(mesh(new THREE.BoxGeometry(0.9, 0.02, 0.5), new THREE.MeshStandardMaterial({ color: 0x5a3b2a, roughness: 1 }), doorX, 0.17, front + 0.4, false));
    g.add(mesh(new THREE.PlaneGeometry(0.36, 0.18), new THREE.MeshStandardMaterial({ map: T.houseNumberTexture(27), roughness: 0.5 }), doorX + 0.95, 0.3 + 1.7, front + 0.01, false));

    // Tejaban del porche con dos columnas.
    g.add(mesh(new THREE.BoxGeometry(2.6, 0.12, 1.5), M.roof, doorX, 0.3 + doorH + 0.55, front + 0.7));
    for (const s of [1, -1]) {
        g.add(mesh(new THREE.CylinderGeometry(0.07, 0.08, doorH + 0.5, 12), M.frame, doorX + s * 1.15, 0.3 + (doorH + 0.5) / 2, front + 1.35));
    }
    const porchBulb = mesh(new THREE.SphereGeometry(0.08, 12, 10), M.bulb, doorX - 0.85, 0.3 + doorH + 0.2, front + 0.08, false);
    g.add(porchBulb);
    const porchLight = new THREE.PointLight(0xffc27a, 0, 9, 1.6);
    porchLight.position.set(doorX - 0.6, 0.3 + doorH + 0.1, front + 0.6);
    g.add(porchLight);

    // Ventanas con marco, cruceta y repisa.
    for (const x of [-2.3, 4.15]) {
        const ww = x > 0 ? 0.9 : 2.0;
        g.add(mesh(new THREE.BoxGeometry(ww, 1.3, 0.04), M.windowGlass, x, 0.3 + 1.75, front + 0.01, false));
        g.add(mesh(new THREE.BoxGeometry(ww + 0.16, 0.08, 0.1), M.frame, x, 0.3 + 2.44, front + 0.04));
        g.add(mesh(new THREE.BoxGeometry(ww + 0.3, 0.08, 0.22), M.frame, x, 0.3 + 1.06, front + 0.1));
        for (const s of [1, -1]) {
            g.add(mesh(new THREE.BoxGeometry(0.08, 1.38, 0.1), M.frame, x + s * (ww / 2 + 0.04), 0.3 + 1.75, front + 0.04));
        }
        g.add(mesh(new THREE.BoxGeometry(0.05, 1.3, 0.06), M.frame, x, 0.3 + 1.75, front + 0.04, false));
        g.add(mesh(new THREE.BoxGeometry(ww, 0.05, 0.06), M.frame, x, 0.3 + 1.75, front + 0.04, false));
        // Macetero bajo la ventana con flores.
        if (ww > 1) {
            g.add(mesh(new THREE.BoxGeometry(ww, 0.22, 0.28), M.stuccoTrim, x, 0.3 + 0.9, front + 0.2));
            for (let i = 0; i < 9; i++) {
                g.add(mesh(new THREE.SphereGeometry(0.07, 8, 6), M.flowers[i % 4], x - ww / 2 + 0.12 + i * (ww - 0.24) / 8, 0.3 + 1.06, front + 0.2, false));
            }
        }
    }
    // Ventanas laterales visibles desde la calle.
    g.add(mesh(new THREE.BoxGeometry(0.04, 1.2, 1.4), M.windowGlass, W / 2 + 0.01, 0.3 + 1.8, 0.5, false));

    // Jardín: andador, setos, árbol pequeño y buzón.
    const yardDepth = 4.4;
    g.add(mesh(new THREE.BoxGeometry(1.3, 0.04, yardDepth), M.pavers, doorX, 0.13, front + 0.8 + yardDepth / 2, false));
    for (const [x, len] of [[-2.4, 4.8], [3.9, 1.8]]) {
        const hedge = mesh(new THREE.BoxGeometry(len, 0.6, 0.6), M.hedge, x, 0.42, front + 1.4);
        g.add(hedge);
    }
    const mailbox = new THREE.Group();
    mailbox.add(mesh(new THREE.BoxGeometry(0.08, 1.0, 0.08), M.metal, 0, 0.6, 0));
    mailbox.add(mesh(rbox(0.3, 0.25, 0.45, 0.08), new THREE.MeshStandardMaterial({ color: 0x1e5f8c, roughness: 0.4, metalness: 0.4 }), 0, 1.2, 0));
    mailbox.position.set(doorX + 1.1, 0, front + 0.8 + yardDepth - 0.2);
    g.add(mailbox);
    // Barda baja al frente.
    for (const [x, len] of [[-2.5, 6.0], [4.0, 1.0]]) {
        g.add(mesh(new THREE.BoxGeometry(len, 0.5, 0.2), M.stuccoTrim, x, 0.37, front + 0.8 + yardDepth - 0.1));
        g.add(mesh(new THREE.BoxGeometry(len + 0.05, 0.06, 0.26), M.frame, x, 0.65, front + 0.8 + yardDepth - 0.1));
    }

    return {
        group: g,
        doorX,
        frontZ: front,
        yardDepth,
        setDoor(open01) {
            doorHinge.rotation.y = -open01 * 1.75;
        },
        setNight(n, doorOpen) {
            M.windowGlass.emissiveIntensity = n * 1.4;
            M.interior.emissiveIntensity = 0.04 + n * 1.1 + doorOpen * 0.12;
            M.bulb.emissiveIntensity = n * 2.5;
            porchLight.intensity = n * 3.5;
        },
    };
}

/* ------------------------------------------------------------------ */
/* Bodega IFIX (origen)                                                */
/* ------------------------------------------------------------------ */

export function createWarehouse(M) {
    const g = new THREE.Group();
    const W = 14;
    const D = 9;
    const H = 5.4;

    g.add(mesh(new THREE.BoxGeometry(W, H, D), M.corrugated, 0, H / 2, 0));
    // Base de block y cornisa.
    g.add(mesh(new THREE.BoxGeometry(W + 0.05, 1.0, D + 0.05), M.sidewalk, 0, 0.5, 0));
    g.add(mesh(new THREE.BoxGeometry(W + 0.3, 0.3, D + 0.3), M.metal, 0, H + 0.15, 0));

    const front = D / 2;
    // Cortina abierta con interior y anaqueles.
    const doorW = 4.4;
    const doorH = 3.8;
    g.add(mesh(new THREE.BoxGeometry(doorW, doorH, 0.1), M.darkInside, -1, doorH / 2, front - 0.04, false));
    g.add(mesh(new THREE.BoxGeometry(doorW, 0.9, 0.12), M.roller, -1, doorH - 0.45, front + 0.02));
    g.add(mesh(new THREE.CylinderGeometry(0.22, 0.22, doorW + 0.3, 14), M.roller, -1, doorH + 0.15, front + 0.18).rotateZ(Math.PI / 2));
    for (const s of [1, -1]) {
        g.add(mesh(new THREE.BoxGeometry(0.15, doorH + 0.3, 0.2), M.paintBrand, -1 + s * (doorW / 2 + 0.07), (doorH + 0.3) / 2, front + 0.05));
    }
    const shelfGeo = new THREE.BoxGeometry(1.6, 0.05, 0.5);
    const boxGeo = rbox(0.4, 0.32, 0.4, 0.015);
    for (const sx of [-2.2, 0.2]) {
        for (let l = 0; l < 3; l++) {
            g.add(mesh(shelfGeo, M.metal, sx, 0.5 + l * 0.95, front - 0.7, false));
            for (let b = 0; b < 3; b++) {
                g.add(mesh(boxGeo, b % 2 ? M.cardboardPlain : M.cardboard, sx - 0.5 + b * 0.5, 0.71 + l * 0.95, front - 0.7, false));
            }
        }
    }
    // Lámpara interior cálida.
    const insideLight = new THREE.PointLight(0xffd7a0, 6, 7, 1.6);
    insideLight.position.set(-1, 3.2, front - 1.2);
    g.add(insideLight);

    // Puerta de servicio y ventana alta.
    g.add(mesh(new THREE.BoxGeometry(1.0, 2.2, 0.08), M.metal, 4.2, 1.1, front + 0.02));
    g.add(mesh(new THREE.BoxGeometry(4, 0.6, 0.06), M.windowGlass, 3.6, H - 1.1, front + 0.01, false));

    // Letrero con la marca.
    const sign = mesh(new THREE.BoxGeometry(7.6, 1.5, 0.15), M.sign, 0, H + 0.95, front - 0.3);
    g.add(sign);
    g.add(mesh(new THREE.BoxGeometry(7.8, 0.1, 0.4), M.metal, 0, H + 0.15, front - 0.2));
    // Lámparas de pared.
    for (const x of [-4.4, 2.4]) {
        g.add(mesh(new THREE.BoxGeometry(0.15, 0.15, 0.4), M.metal, x, 4.25, front + 0.2));
        g.add(mesh(new THREE.BoxGeometry(0.35, 0.06, 0.3), M.bulb, x, 4.15, front + 0.3, false));
    }
    const yardLight = new THREE.PointLight(0xffe2b8, 0, 14, 1.5);
    yardLight.position.set(-1, 4.3, front + 1.4);
    g.add(yardLight);

    // Andén de concreto, tarima con cajas y extintor.
    g.add(mesh(new THREE.BoxGeometry(W, 0.12, 2.2), M.sidewalk, 0, 0.06, front + 1.1, false));
    const pallet = new THREE.Group();
    pallet.add(mesh(new THREE.BoxGeometry(1.2, 0.14, 1.0), M.pallet, 0, 0.07, 0));
    const stack = [[-0.3, 0, -0.25], [0.3, 0, -0.25], [-0.3, 0, 0.25], [0.3, 0, 0.25], [-0.3, 1, -0.25], [0.3, 1, 0], [0, 2, -0.1]];
    for (const [x, l, z] of stack) {
        const b = mesh(rbox(0.56, 0.42, 0.48, 0.015), l % 2 ? M.cardboard : M.cardboardPlain, x, 0.14 + 0.21 + l * 0.42, z);
        b.rotation.y = (l * 0.07) % 0.1;
        pallet.add(b);
    }
    pallet.position.set(-4.6, 0.12, front + 1.0);
    g.add(pallet);
    g.add(mesh(new THREE.CylinderGeometry(0.1, 0.1, 0.5, 12), M.warning, 5.2, 0.9, front + 0.12));

    return {
        group: g,
        frontZ: front,
        doorX: -1,
        palletX: -4.6,
        setNight(n) {
            M.sign.emissiveIntensity = 0.05 + n * 0.9;
            yardLight.intensity = n * 28;
            insideLight.intensity = 4 + n * 4;
        },
    };
}

/* ------------------------------------------------------------------ */
/* Entorno                                                             */
/* ------------------------------------------------------------------ */

function blobGeometry(radius, seed, detail = 2) {
    const geo = new THREE.IcosahedronGeometry(radius, detail);
    const random = T.rng(seed);
    const pos = geo.attributes.position;
    const v = new THREE.Vector3();
    const cache = new Map();
    for (let i = 0; i < pos.count; i++) {
        v.fromBufferAttribute(pos, i);
        const key = `${v.x.toFixed(3)},${v.y.toFixed(3)},${v.z.toFixed(3)}`;
        if (!cache.has(key)) {
            cache.set(key, 0.82 + random() * 0.32);
        }
        v.multiplyScalar(cache.get(key));
        pos.setXYZ(i, v.x, v.y * 0.9, v.z);
    }
    geo.computeVertexNormals();

    return geo;
}

/** Variantes de árbol (geometrías compartidas entre clones). */
export function createTreeFactory(M) {
    const trunkGeo = new THREE.CylinderGeometry(0.12, 0.24, 2.6, 12);
    const branchGeo = new THREE.CylinderGeometry(0.04, 0.08, 1.3, 8);
    const blobs = [0, 1, 2, 3, 4].map((i) => blobGeometry(0.85, 100 + i, 3));

    const variants = [0, 1, 2].map((v) => {
        const g = new THREE.Group();
        const random = T.rng(200 + v);
        const h = 2.3 + v * 0.5;
        const trunk = mesh(trunkGeo, M.trunk, 0, h / 2, 0);
        trunk.scale.y = h / 2.6;
        trunk.rotation.z = (random() - 0.5) * 0.08;
        g.add(trunk);
        for (let i = 0; i < 3; i++) {
            const a = (i / 3) * Math.PI * 2 + random();
            const branch = mesh(branchGeo, M.trunk, Math.cos(a) * 0.3, h + 0.1, Math.sin(a) * 0.3);
            branch.rotation.set(Math.sin(a) * 0.7, 0, -Math.cos(a) * 0.7);
            g.add(branch);
        }
        // Copa: racimos de follaje repartidos en un elipsoide.
        const n = 11 + v * 3;
        const crownW = 1.5 + v * 0.25;
        const crownH = 1.3 + v * 0.3;
        for (let i = 0; i < n; i++) {
            const a = random() * Math.PI * 2;
            const r = Math.sqrt(random()) * crownW;
            const y = h + 0.9 + (random() - 0.35) * crownH * 1.6 * (1 - (r / crownW) * 0.5);
            const leaf = mesh(blobs[(i + v) % blobs.length], M.leaves[(i * 7 + v) % M.leaves.length],
                Math.cos(a) * r, y, Math.sin(a) * r);
            leaf.scale.setScalar(0.65 + random() * 0.5);
            leaf.rotation.set(random() * 3, random() * 3, 0);
            g.add(leaf);
        }

        return g;
    });

    return (i) => variants[i % variants.length].clone();
}

export function createBush(M, seed) {
    const g = new THREE.Group();
    const random = T.rng(seed);
    const geo = blobGeometry(0.45, seed, 1);
    for (let i = 0; i < 3; i++) {
        const b = mesh(geo, M.leaves[i % M.leaves.length], (random() - 0.5) * 0.7, 0.3 + random() * 0.15, (random() - 0.5) * 0.4);
        b.scale.setScalar(0.7 + random() * 0.5);
        g.add(b);
    }

    return g;
}

export function createLampPost(M, withLight) {
    const g = new THREE.Group();
    g.add(mesh(new THREE.CylinderGeometry(0.07, 0.11, 6, 10), M.metal, 0, 3, 0));
    g.add(mesh(new THREE.CylinderGeometry(0.16, 0.2, 0.3, 10), M.metal, 0, 0.15, 0));
    const arm = mesh(new THREE.CylinderGeometry(0.04, 0.04, 1.6, 8), M.metal, 0, 5.85, 0.75);
    arm.rotation.x = Math.PI / 2;
    g.add(arm);
    g.add(mesh(rbox(0.32, 0.12, 0.6, 0.05), M.metal, 0, 5.8, 1.5));
    g.add(mesh(new THREE.BoxGeometry(0.26, 0.03, 0.5), M.bulb, 0, 5.73, 1.5, false));
    if (withLight) {
        const light = new THREE.PointLight(0xffd29a, 0, 16, 1.4);
        light.position.set(0, 5.5, 1.6);
        g.add(light);
        g.userData.light = light;
    }

    return g;
}

const HOUSE_COLORS = ['#e5b54a', '#d4704a', '#6fa3c7', '#e9a3b6', '#9cc28f', '#f0e6d2'];

/** Casas de colores para el fondo del barrio (sencillas, se ven lejos). */
export function createBackgroundHouse(M, seed) {
    const random = T.rng(seed);
    const g = new THREE.Group();
    const w = 6 + random() * 3;
    const h = 2.8 + random() * 2.6;
    const d = 6;
    const color = HOUSE_COLORS[Math.floor(random() * HOUSE_COLORS.length)];
    const wall = new THREE.MeshStandardMaterial({ map: T.stuccoTexture(color, seed), roughness: 0.95 });
    g.add(mesh(new THREE.BoxGeometry(w, h, d), wall, 0, h / 2, 0));
    g.add(mesh(new THREE.BoxGeometry(w + 0.2, 0.25, d + 0.2), M.frame, 0, h + 0.12, 0));
    if (random() > 0.45) {
        // Techo de teja.
        const roof = mesh(new THREE.ConeGeometry(Math.max(w, d) * 0.72, 1.6, 4), M.roof, 0, h + 1.0, 0);
        roof.rotation.y = Math.PI / 4;
        roof.scale.set(w / Math.max(w, d), 1, d / Math.max(w, d));
        g.add(roof);
    } else {
        // Azotea con tinaco.
        g.add(mesh(new THREE.CylinderGeometry(0.5, 0.5, 0.9, 14), M.darkInside, w / 2 - 1, h + 0.7, -1));
        g.add(mesh(new THREE.BoxGeometry(w + 0.2, 0.5, 0.15), wall, 0, h + 0.3, d / 2));
    }
    // Ventanas y puerta.
    const floors = h > 4.2 ? 2 : 1;
    for (let f = 0; f < floors; f++) {
        for (const x of [-w / 4, w / 4]) {
            g.add(mesh(new THREE.BoxGeometry(1.1, 1.0, 0.05), M.windowGlass, x + (f ? 0 : -0.3), 1.6 + f * 2.2, d / 2 + 0.01, false));
            g.add(mesh(new THREE.BoxGeometry(1.25, 0.08, 0.15), M.frame, x + (f ? 0 : -0.3), 1.06 + f * 2.2, d / 2 + 0.06, false));
        }
    }
    g.add(mesh(new THREE.BoxGeometry(0.95, 2.0, 0.05), M.door, w / 4 + 0.9, 1.0, d / 2 + 0.01, false));

    return g;
}

/** Cerros lejanos con relieve suave. */
export function createHills(M) {
    const geo = new THREE.PlaneGeometry(600, 60, 120, 12);
    const pos = geo.attributes.position;
    for (let i = 0; i < pos.count; i++) {
        const x = pos.getX(i);
        const y = pos.getY(i);
        const t = (y + 30) / 60;
        const h = (Math.sin(x * 0.02) * 0.5 + Math.sin(x * 0.053 + 1.3) * 0.3 + Math.sin(x * 0.11) * 0.12 + 0.9) * 14 * t;
        pos.setY(i, h);
        pos.setZ(i, -y * 0.6);
    }
    geo.computeVertexNormals();
    const m = mesh(geo, M.hills, 0, -1, 0, false);
    m.receiveShadow = false;

    return m;
}

export function createLooseBox(M) {
    return mesh(rbox(0.42, 0.3, 0.34, 0.015), M.cardboard);
}
