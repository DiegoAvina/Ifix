/**
 * Escena 3D del envío (three.js), decorativa: la camioneta de IFIX se
 * carga en la bodega, sale a carretera, recorre el barrio y el repartidor
 * deja el paquete en la puerta del cliente. Cada estado del envío tiene
 * su propia animación en bucle y, cuando el estado avanza, la escena
 * recorre las etapas intermedias en orden.
 *
 *   preparing        → cargando la camioneta en la bodega
 *   in_transit       → en carretera
 *   out_for_delivery → en el barrio, más despacio
 *   delivered        → estacionada frente a la casa, paquete en la puerta
 *   review           → detenida con intermitentes y triángulo
 *
 * Uso: const scene = createShipmentScene(host, { state, from, night });
 *      scene.setState('in_transit'); scene.setNight(true); scene.dispose();
 */
import * as THREE from 'three';
import { RoomEnvironment } from 'three/addons/environments/RoomEnvironment.js';
import { EffectComposer } from 'three/addons/postprocessing/EffectComposer.js';
import { RenderPass } from 'three/addons/postprocessing/RenderPass.js';
import { UnrealBloomPass } from 'three/addons/postprocessing/UnrealBloomPass.js';
import { OutputPass } from 'three/addons/postprocessing/OutputPass.js';
import * as Models from './models.js';
import { cloudTexture, rng, skyTexture } from './textures.js';

export const RANK = { preparing: 0, in_transit: 1, out_for_delivery: 2, delivered: 3 };

const LANE_Z = -2.0;
const CURB_Z = -4.1;
const WAREHOUSE_Z = -13;
const HOUSE_Z = -14.6;
const LOAD_X = 4.6;
const WALK_SPEED = 1.6;
const SPEED = { 1: 13, 2: 6.5 };
/** Segundos mínimos en cada etapa cuando la escena se pone al día. */
const DWELL = { 0: 2.6, 1: 4.5, 2: 4.2 };
const SPAN = 96;
const LOOK_Z = -5.5;
const FOV = 30;

const lerp = THREE.MathUtils.lerp;
const clamp = THREE.MathUtils.clamp;
const smooth = (t) => t * t * (3 - 2 * t);

export function createShipmentScene(host, { state, from = state, night = false, reducedMotion = false } = {}) {
    /* -------------------------------------------------------------- */
    /* Renderer, cámara y postproceso                                  */
    /* -------------------------------------------------------------- */
    const renderer = new THREE.WebGLRenderer({ antialias: true, powerPreference: 'high-performance' });
    const pixelRatio = Math.min(window.devicePixelRatio || 1, 1.75);
    renderer.setPixelRatio(pixelRatio);
    renderer.toneMapping = THREE.ACESFilmicToneMapping;
    renderer.toneMappingExposure = 1;
    renderer.shadowMap.enabled = true;
    renderer.shadowMap.type = THREE.PCFSoftShadowMap;

    const canvas = renderer.domElement;
    canvas.className = 'shipment-scene__canvas';
    canvas.setAttribute('aria-hidden', 'true');
    canvas.style.cssText = 'position:absolute;inset:0;width:100%;height:100%;display:block;opacity:0;transition:opacity .7s ease';
    host.prepend(canvas);

    const scene = new THREE.Scene();
    const camera = new THREE.PerspectiveCamera(FOV, 2, 0.5, 400);

    const pmrem = new THREE.PMREMGenerator(renderer);
    const room = new RoomEnvironment();
    const envTexture = pmrem.fromScene(room, 0.04).texture;
    room.dispose?.();
    pmrem.dispose();
    scene.environment = envTexture;

    const skyDay = skyTexture(false);
    const skyNight = skyTexture(true);
    const fogDay = new THREE.Color(0xd6e4ee);
    const fogNight = new THREE.Color(0x1d2840);
    scene.background = skyDay;
    scene.fog = new THREE.Fog(fogDay.clone(), 45, 170);

    const composerTarget = new THREE.WebGLRenderTarget(1, 1, { type: THREE.HalfFloatType, samples: 4 });
    const composer = new EffectComposer(renderer, composerTarget);
    composer.addPass(new RenderPass(scene, camera));
    const bloom = new UnrealBloomPass(new THREE.Vector2(256, 256), 0, 0.5, 0.8);
    composer.addPass(bloom);
    composer.addPass(new OutputPass());

    /* -------------------------------------------------------------- */
    /* Luces                                                           */
    /* -------------------------------------------------------------- */
    const hemiSky = { day: new THREE.Color(0xcfe3ff), night: new THREE.Color(0x30406e) };
    const hemiGround = { day: new THREE.Color(0x5d4c35), night: new THREE.Color(0x14110d) };
    const hemi = new THREE.HemisphereLight(hemiSky.day.clone(), hemiGround.day.clone(), 0.9);
    const sunColor = { day: new THREE.Color(0xfff0d8), night: new THREE.Color(0x9db2ff) };
    const sun = new THREE.DirectionalLight(sunColor.day.clone(), 3);
    const big = host.clientWidth > 640;
    sun.castShadow = true;
    sun.shadow.mapSize.set(big ? 2048 : 1024, big ? 2048 : 1024);
    Object.assign(sun.shadow.camera, { left: -28, right: 28, top: 22, bottom: -22, near: 1, far: 110 });
    sun.shadow.camera.updateProjectionMatrix();
    sun.shadow.bias = -0.0004;
    sun.shadow.normalBias = 0.03;
    sun.shadow.radius = 3;
    const SUN_OFFSET = new THREE.Vector3(-20, 26, 4);
    scene.add(hemi, sun, sun.target);

    /* -------------------------------------------------------------- */
    /* Suelo: pasto, carretera, banquetas y guarniciones               */
    /* -------------------------------------------------------------- */
    const M = Models.createMaterials();
    const extraMaterials = [];
    const tiled = (material, rx, ry) => {
        const m = material.clone();
        m.map = material.map.clone();
        m.map.repeat.set(rx, ry);
        m.map.needsUpdate = true;
        if (material.roughnessMap) {
            m.roughnessMap = material.roughnessMap.clone();
            m.roughnessMap.repeat.set(rx, ry);
            m.roughnessMap.needsUpdate = true;
        }
        extraMaterials.push(m);

        return m;
    };

    const ground = new THREE.Group();
    scene.add(ground);
    const LEN = 264;
    const grass = new THREE.Mesh(new THREE.PlaneGeometry(LEN, 140), tiled(M.grass, LEN / 10, 14));
    grass.rotation.x = -Math.PI / 2;
    grass.position.set(0, -0.01, -40);
    grass.receiveShadow = true;
    ground.add(grass);

    const road = new THREE.Mesh(new THREE.PlaneGeometry(LEN, 8), tiled(M.road, LEN / 8, 1));
    road.rotation.x = -Math.PI / 2;
    road.receiveShadow = true;
    ground.add(road);

    const sidewalkMat = tiled(M.sidewalk, LEN / 6, 1);
    const curbMat = M.curb;
    for (const [z, depth] of [[-5.3, 2.4], [5.0, 2.0]]) {
        const walk = new THREE.Mesh(new THREE.BoxGeometry(LEN, 0.12, depth), sidewalkMat);
        walk.position.set(0, 0.06, z);
        walk.receiveShadow = true;
        ground.add(walk);
    }
    for (const z of [CURB_Z, 4.05]) {
        const curb = new THREE.Mesh(new THREE.BoxGeometry(LEN, 0.17, 0.2), curbMat);
        curb.position.set(0, 0.085, z);
        curb.receiveShadow = true;
        curb.castShadow = true;
        ground.add(curb);
    }

    const hills = Models.createHills(M);
    hills.position.z = -120;
    scene.add(hills);

    // Nubes lejanas.
    const clouds = [];
    const cloudRandom = rng(808);
    for (let i = 0; i < 7; i++) {
        const material = new THREE.SpriteMaterial({ map: cloudTexture(300 + i), transparent: true, opacity: 0.9, fog: false, depthWrite: false });
        extraMaterials.push(material);
        const sprite = new THREE.Sprite(material);
        sprite.scale.set(60 + cloudRandom() * 40, 22 + cloudRandom() * 10, 1);
        sprite.userData.baseX = i * 60 + cloudRandom() * 30;
        sprite.position.set(0, 38 + cloudRandom() * 22, -190 - cloudRandom() * 40);
        scene.add(sprite);
        clouds.push(sprite);
    }

    /* -------------------------------------------------------------- */
    /* Escenografía fija y elementos que se repiten                    */
    /* -------------------------------------------------------------- */
    const warehouse = Models.createWarehouse(M);
    warehouse.group.position.set(0, 0, WAREHOUSE_Z);
    scene.add(warehouse.group);
    const PICK = { x: warehouse.palletX + 0.95, z: WAREHOUSE_Z + warehouse.frontZ + 1.0 };
    const REAR_LOAD = { x: LOAD_X - 3.0 - 0.6, z: LANE_Z };

    const house = Models.createHouse(M);
    house.group.position.z = HOUSE_Z;
    house.group.visible = false;
    scene.add(house.group);

    const props = [];
    const addProp = (obj, baseX, z, half, zone = true) => {
        obj.position.z = z;
        obj.userData.baseX = baseX;
        obj.userData.half = half;
        obj.userData.zone = zone;
        scene.add(obj);
        props.push(obj);
    };
    const random = rng(500);
    const tree = Models.createTreeFactory(M);
    for (let x = 0, i = 0; x < SPAN; x += 10 + random() * 4, i++) {
        const t = tree(i);
        t.rotation.y = random() * Math.PI * 2;
        t.scale.setScalar(0.85 + random() * 0.35);
        addProp(t, x, -7.6 - random() * 1.2, 2);
    }
    for (let x = 3, i = 0; x < SPAN; x += 7 + random() * 5, i++) {
        const t = tree(i + 1);
        t.scale.setScalar(1.2 + random() * 0.5);
        addProp(t, x, -24 - random() * 10, 2, false);
    }
    const lampLights = [];
    for (let x = 6; x < SPAN; x += 24) {
        const lamp = Models.createLampPost(M, true);
        lampLights.push(lamp.userData.light);
        addProp(lamp, x, -4.5, 1);
    }
    for (let x = 2, i = 0; x < SPAN; x += 12 + random() * 3, i++) {
        if (random() > 0.82) {
            continue;
        }
        addProp(Models.createBackgroundHouse(M, 900 + i), x, -17 - random() * 2.5, 5);
    }
    for (let x = 1, i = 0; x < SPAN; x += 5 + random() * 6, i++) {
        const bush = Models.createBush(M, 1200 + i);
        bush.scale.setScalar(0.7 + random() * 0.4);
        addProp(bush, x, 6.6 + random() * 1.5, 1, false);
    }

    /* -------------------------------------------------------------- */
    /* Actores                                                         */
    /* -------------------------------------------------------------- */
    const truck = Models.createTruck(M);
    truck.group.position.z = LANE_Z;
    scene.add(truck.group);

    // Sombras de contacto: asientan los objetos en el piso (oclusión suave).
    const contactGeo = new THREE.PlaneGeometry(1, 1).rotateX(-Math.PI / 2);
    const contact = (w, d, y = 0.012) => {
        const m = new THREE.Mesh(contactGeo, M.contact);
        m.scale.set(w, 1, d);
        m.position.y = y;
        m.renderOrder = 1;

        return m;
    };
    truck.group.add(contact(7.6, 3.4));

    const courier = Models.createCourier(M);
    courier.group.add(contact(0.9, 0.9, 0.01));
    scene.add(courier.group);

    const parcel = Models.createLooseBox(M);
    parcel.visible = false;
    scene.add(parcel);

    /* -------------------------------------------------------------- */
    /* Director                                                        */
    /* -------------------------------------------------------------- */
    let target = state;
    let mode = 'loading';
    let modeTime = 0;
    let shown = 0;
    let dwell = 0;
    let truckX = LOAD_X;
    let speed = 0;
    let accel = 0;
    let houseX = null;
    let stopX = 0;
    let doorX = 0;
    let houseDoor = 0;
    let houseDoorTarget = 0;

    const pos = new THREE.Vector2();
    let yaw = 0;
    let yawTarget = 0;
    let carry = false;
    let wave = false;
    let walkSpeed = 0;
    let courierVisible = true;
    const tasks = [];

    const walk = (x, z) => ({ type: 'walk', x, z });
    const face = (angle, t = 0.35) => ({ type: 'face', angle, t });
    const wait = (t, waving = false) => ({ type: 'wait', t, waving });
    const run = (fn) => ({ type: 'do', fn });
    const FACE_POS_X = Math.PI / 2;
    const FACE_NEG_X = -Math.PI / 2;
    const FACE_CAMERA = 0;
    const FACE_HOUSE = Math.PI;

    const targetRank = () => RANK[target] ?? null;

    function setMode(next) {
        mode = next;
        modeTime = 0;
    }

    function placeHouse(x) {
        houseX = x;
        house.group.position.x = x;
        house.group.visible = true;
        doorX = x + house.doorX;
        stopX = doorX - 4.2;
    }

    function hideHouse() {
        houseX = null;
        house.group.visible = false;
        houseDoor = houseDoorTarget = 0;
        house.setDoor(0);
        parcel.visible = false;
    }

    function enterLoading() {
        setMode('loading');
        shown = 0;
        truckX = LOAD_X;
        speed = 0;
        hideHouse();
        truck.setDoors(true, true);
        truck.setHazard(false);
        courierVisible = true;
        carry = !!reducedMotion;
        pos.set(reducedMotion ? REAR_LOAD.x : PICK.x, reducedMotion ? REAR_LOAD.z : PICK.z);
        yaw = yawTarget = reducedMotion ? FACE_POS_X : FACE_NEG_X;
        tasks.length = 0;
    }

    function queueLoadingCycle() {
        tasks.push(
            walk(PICK.x, PICK.z), face(FACE_NEG_X), run(() => { carry = true; }), wait(0.45),
            walk(REAR_LOAD.x, REAR_LOAD.z), face(FACE_POS_X), wait(0.35), run(() => { carry = false; }), wait(0.3),
        );
    }

    function startBoarding() {
        setMode('boarding');
        tasks.length = 0;
        if (carry) {
            tasks.push(walk(REAR_LOAD.x, REAR_LOAD.z), face(FACE_POS_X), run(() => { carry = false; }), wait(0.25));
        } else {
            tasks.push(walk(REAR_LOAD.x, REAR_LOAD.z), face(FACE_POS_X));
        }
        tasks.push(
            run(() => truck.setDoors(false)), wait(0.9),
            walk(REAR_LOAD.x, -3.5), walk(truckX + 1.9, -3.5), face(FACE_HOUSE, 0.3),
            run(() => { courierVisible = false; }), wait(0.7),
            run(() => { setMode('driving'); shown = 1; dwell = 0; }),
        );
    }

    function enterDriving(rank, x, v) {
        setMode('driving');
        shown = rank;
        dwell = 0;
        truckX = x;
        speed = v;
        hideHouse();
        truck.setDoors(false, true);
        courierVisible = false;
        carry = false;
        tasks.length = 0;
    }

    function startArrival() {
        setMode('arriving');
        placeHouse(Math.round(truckX + 46));
    }

    function startDelivery() {
        setMode('delivering');
        const rearX = truckX - 3.65;
        courierVisible = true;
        carry = false;
        pos.set(truckX + 1.9, -3.5);
        yaw = yawTarget = FACE_HOUSE;
        tasks.length = 0;
        tasks.push(
            wait(0.4),
            walk(rearX, -3.5), walk(rearX, LANE_Z), face(FACE_POS_X),
            run(() => truck.setDoors(true)), wait(1.2), run(() => { carry = true; }), wait(0.45),
            run(() => truck.setDoors(false)),
            walk(rearX, -3.6), walk(doorX - 0.25, -5.6), walk(doorX - 0.25, -9.75),
            face(FACE_HOUSE), wait(0.25),
            run(() => { carry = false; placeParcel(); }), wait(0.7),
            run(() => { houseDoorTarget = 1; }), wait(1.3),
            walk(doorX - 1.0, -9.4), face(FACE_CAMERA, 0.5), wait(2.6, true),
            run(() => setMode('done')),
        );
    }

    function placeParcel() {
        parcel.visible = true;
        parcel.position.set(doorX + 0.5, 0.16 + 0.15, HOUSE_Z + house.frontZ + 0.45);
        parcel.rotation.y = 0.18;
    }

    function enterDelivered() {
        placeHouse(520);
        truckX = stopX;
        speed = 0;
        setMode('done');
        shown = 3;
        truck.setDoors(false, true);
        truck.setHazard(false);
        courierVisible = true;
        carry = false;
        pos.set(doorX - 1.0, -9.4);
        yaw = yawTarget = FACE_CAMERA;
        placeParcel();
        houseDoor = houseDoorTarget = 1;
        tasks.length = 0;
    }

    function jumpTo(s) {
        switch (s) {
            case 'in_transit':
                enterDriving(1, 160, reducedMotion ? 0 : SPEED[1]);
                break;
            case 'out_for_delivery':
                enterDriving(2, 320, reducedMotion ? 0 : SPEED[2]);
                break;
            case 'review':
                enterDriving(1, 220, 0);
                break;
            case 'delivered':
                enterDelivered();
                break;
            default:
                enterLoading();
        }
    }

    /** Avanza la cola de acciones del repartidor. */
    function runTasks(dt) {
        walkSpeed = 0;
        wave = false;
        let guard = 8;
        while (tasks.length && guard-- > 0) {
            const task = tasks[0];
            if (task.type === 'walk') {
                const dx = task.x - pos.x;
                const dz = task.z - pos.y;
                const dist = Math.hypot(dx, dz);
                if (dist < 0.03) {
                    tasks.shift();
                    continue;
                }
                const step = Math.min(dist, WALK_SPEED * dt);
                pos.x += (dx / dist) * step;
                pos.y += (dz / dist) * step;
                walkSpeed = WALK_SPEED;
                yawTarget = Math.atan2(dx, dz);

                return;
            }
            if (task.type === 'face') {
                yawTarget = task.angle;
                task.t -= dt;
                if (task.t <= 0) {
                    tasks.shift();
                }

                return;
            }
            if (task.type === 'wait') {
                wave = task.waving;
                task.t -= dt;
                if (task.t <= 0) {
                    tasks.shift();
                }

                return;
            }
            task.fn();
            tasks.shift();
        }
    }

    function direct(dt) {
        modeTime += dt;
        dwell += dt;
        const rank = targetRank();
        const prevSpeed = speed;

        if (mode === 'loading') {
            if (rank !== null && rank >= 1 && modeTime > DWELL[0]) {
                startBoarding();
            } else if (!tasks.length) {
                queueLoadingCycle();
            }
        } else if (mode === 'driving') {
            if (rank !== null && rank > shown && dwell > DWELL[shown]) {
                shown += 1;
                dwell = 0;
                if (shown >= 3) {
                    startArrival();
                }
            }
            const desired = target === 'review' ? 0 : SPEED[Math.min(shown, 2)];
            const a = clamp((desired - speed) * 1.1, -4.5, 2.6);
            speed = Math.max(0, speed + a * dt);
            if (Math.abs(desired - speed) < 0.02) {
                speed = desired;
            }
        } else if (mode === 'arriving') {
            const remaining = stopX - truckX;
            const desired = Math.min(SPEED[2], Math.sqrt(2 * 2.1 * Math.max(remaining, 0)));
            speed = Math.min(desired, speed + 2.4 * dt);
            if (remaining < 0.04) {
                truckX = stopX;
                speed = 0;
                startDelivery();
            }
        } else if (mode === 'done' && !tasks.length) {
            tasks.push(wait(4.5), wait(2.2, true));
        }

        truckX += speed * dt;
        accel = dt > 0 ? (speed - prevSpeed) / dt : 0;
        truck.setHazard(mode === 'driving' && target === 'review' && speed < 1);

        runTasks(dt);
    }

    /* -------------------------------------------------------------- */
    /* Cámara, entorno y noche                                         */
    /* -------------------------------------------------------------- */
    let focus = 0;
    let distance = 16;
    let nightK = night ? 1 : 0;
    let nightTarget = nightK;
    let time = 0;

    function desiredFocus() {
        const finalFocus = houseX !== null ? (stopX + doorX) / 2 - 0.3 : truckX;
        switch (mode) {
            case 'loading':
            case 'boarding':
                return LOAD_X - 2.3;
            case 'driving':
                return truckX + 1 + speed * 0.12;
            case 'arriving': {
                const k = smooth(clamp(1 - (stopX - truckX) / 34, 0, 1));

                return lerp(truckX + 1 + speed * 0.12, finalFocus, k);
            }
            default:
                return finalFocus;
        }
    }

    function placeCamera() {
        const sway = reducedMotion ? 0 : 1;
        camera.position.set(
            focus - 2.4 + Math.sin(time * 0.37) * 0.18 * sway,
            3.2 + distance * 0.24 + Math.sin(time * 0.51) * 0.06 * sway,
            LOOK_Z + distance,
        );
        camera.lookAt(focus, 2.2, LOOK_Z);

        sun.target.position.set(focus, 0, -6);
        sun.position.copy(sun.target.position).add(SUN_OFFSET);

        ground.position.x = Math.round(focus / 24) * 24;
        hills.position.x = focus * 0.6;
        for (const cloud of clouds) {
            const span = 420;
            const bx = cloud.userData.baseX + time * 0.8;
            cloud.position.x = focus * 0.8 + ((((bx - focus * 0.2) % span) + span) % span) - span / 2;
        }

        for (const p of props) {
            const { baseX, half, zone } = p.userData;
            const x = baseX + SPAN * Math.round((focus - baseX) / SPAN);
            p.position.x = x;
            const nearWarehouse = Math.abs(x) < 8 + half;
            const nearHouse = houseX !== null && Math.abs(x - houseX) < 6.5 + half;
            p.visible = !(zone && (nearWarehouse || nearHouse));
        }
    }

    function applyNight(n) {
        hemi.color.lerpColors(hemiSky.day, hemiSky.night, n);
        hemi.groundColor.lerpColors(hemiGround.day, hemiGround.night, n);
        hemi.intensity = lerp(0.9, 0.35, n);
        sun.color.lerpColors(sunColor.day, sunColor.night, n);
        sun.intensity = lerp(3, 0.45, n);
        scene.environmentIntensity = lerp(0.75, 0.12, n);
        scene.fog.color.lerpColors(fogDay, fogNight, n);
        scene.background = n > 0.5 ? skyNight : skyDay;
        renderer.toneMappingExposure = lerp(1, 1.3, n);
        bloom.strength = n * 0.6;
        for (const light of lampLights) {
            light.intensity = n * 30;
        }
        for (const cloud of clouds) {
            cloud.material.opacity = lerp(0.9, 0.12, n);
        }
        truck.setNight(n);
        house.setNight(n, houseDoor);
        warehouse.setNight(n);
    }

    function resize() {
        const w = Math.max(1, host.clientWidth);
        const h = Math.max(1, host.clientHeight);
        renderer.setSize(w, h, false);
        composer.setPixelRatio(pixelRatio);
        composer.setSize(w, h);
        bloom.resolution.set(w / 2, h / 2);
        camera.aspect = w / h;
        camera.updateProjectionMatrix();
        const tanHalf = Math.tan(THREE.MathUtils.degToRad(FOV / 2));
        const needWidth = camera.aspect < 1.6 ? 17 : 25;
        distance = Math.max(13, needWidth / (2 * tanHalf * camera.aspect));
        if (!running) {
            render();
        }
    }

    function step(dt) {
        time += dt;
        direct(dt);

        // Repartidor.
        let diff = yawTarget - yaw;
        diff = Math.atan2(Math.sin(diff), Math.cos(diff));
        yaw += diff * Math.min(1, dt * 9);
        const groundY = pos.y < CURB_Z ? 0.12 : 0;
        courier.group.position.set(pos.x, groundY, pos.y);
        courier.group.rotation.y = yaw;
        courier.group.visible = courierVisible;
        courier.update(dt, { speed: walkSpeed, carry, wave });

        // Camioneta.
        truck.group.position.x = truckX;
        truck.update(dt, speed, accel, time);

        // Puerta de la casa.
        houseDoor += (houseDoorTarget - houseDoor) * Math.min(1, dt * 2.5);
        house.setDoor(smooth(clamp(houseDoor, 0, 1)));

        nightK += (nightTarget - nightK) * Math.min(1, dt * 2);
        applyNight(nightK);

        focus += (desiredFocus() - focus) * Math.min(1, dt * 2.2);
        placeCamera();
    }

    function render() {
        if (nightK > 0.02) {
            composer.render();
        } else {
            renderer.render(scene, camera);
        }
        canvas.style.opacity = '1';
    }

    /** Coloca todo en su sitio sin animar (inicio o movimiento reducido). */
    function settle() {
        courier.update(1, { speed: 0, carry, wave: false });
        truck.update(0, speed, 0, time);
        house.setDoor(houseDoor);
        applyNight(nightK);
        focus = desiredFocus();
        courier.group.position.set(pos.x, pos.y < CURB_Z ? 0.12 : 0, pos.y);
        courier.group.rotation.y = yaw;
        courier.group.visible = courierVisible;
        truck.group.position.x = truckX;
        placeCamera();
    }

    /* -------------------------------------------------------------- */
    /* Ciclo de vida                                                   */
    /* -------------------------------------------------------------- */
    let running = false;
    let last = 0;

    function frame() {
        const now = performance.now();
        const dt = clamp((now - last) / 1000 || 0, 0, 0.05);
        last = now;
        step(dt);
        render();
    }

    const resizeObserver = new ResizeObserver(resize);
    resizeObserver.observe(host);

    jumpTo(RANK[from] !== undefined && RANK[target] !== undefined && RANK[from] <= RANK[target] ? from : target);
    if (reducedMotion) {
        jumpTo(target);
    }
    resize();
    settle();
    render();

    return {
        get state() {
            return target;
        },
        start() {
            if (running || reducedMotion) {
                return;
            }
            running = true;
            last = performance.now();
            renderer.setAnimationLoop(frame);
        },
        stop() {
            running = false;
            renderer.setAnimationLoop(null);
        },
        setState(next) {
            if (next === target) {
                return;
            }
            const backwards = RANK[next] !== undefined && RANK[next] < shown;
            target = next;
            if (reducedMotion || backwards) {
                jumpTo(next);
                settle();
                render();
            }
        },
        /** Adelanta la simulación (pruebas y capturas) y dibuja un cuadro. */
        advance(seconds) {
            for (let t = 0; t < seconds; t += 1 / 30) {
                step(1 / 30);
            }
            render();
        },
        setNight(on) {
            nightTarget = on ? 1 : 0;
            if (reducedMotion || !running) {
                nightK = nightTarget;
                settle();
                render();
            }
        },
        dispose() {
            this.stop();
            resizeObserver.disconnect();
            const materials = new Set(extraMaterials);
            const textures = new Set([skyDay, skyNight, envTexture]);
            scene.traverse((o) => {
                o.geometry?.dispose();
                const list = Array.isArray(o.material) ? o.material : o.material ? [o.material] : [];
                list.forEach((m) => materials.add(m));
            });
            Object.values(M).flat().forEach((m) => materials.add(m));
            materials.forEach((m) => {
                for (const key of ['map', 'roughnessMap', 'emissiveMap']) {
                    if (m[key]) {
                        textures.add(m[key]);
                    }
                }
                m.dispose();
            });
            textures.forEach((t) => t.dispose());
            composerTarget.dispose();
            composer.dispose?.();
            bloom.dispose();
            renderer.dispose();
            renderer.forceContextLoss();
            canvas.remove();
        },
    };
}
