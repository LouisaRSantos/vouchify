/*
 * The shell of the 3D egg on the page's side, for egg3d.js and reveal3d.js (both lazy chunks): gets its shape (eggshell.js) and makes
 * the shards from it. "Heavy visuals" in docs/design.md.
 */
let made;

/** The shape, built once in a worker so the page never waits for it. No worker (an old browser, `npm run dev`): built here. */
export const eggShape = () =>
    (made ??= new Promise((ok, no) => {
        const w = new Worker(new URL('./eggshell.worker.js', import.meta.url));
        w.onmessage = (e) => {
            ok(e.data);
            w.terminate();
        };
        w.onerror = no;
    }).catch(async () => (await import('./eggshell.js')).eggshell()));

/** The shards as meshes in `body`: { m, c, far, ax, an, ph }, the names of eggshell.js. */
export function shardsOf(T, shape, body) {
    const mat = new T.MeshStandardMaterial({ vertexColors: true, roughness: 0.5, side: T.DoubleSide });
    return shape.map((s) => {
        const g = new T.BufferGeometry();
        for (const [k, a] of [['position', s.pos], ['normal', s.nor], ['color', s.col]]) g.setAttribute(k, new T.BufferAttribute(a, 3));
        const c = new T.Vector3(...s.c);
        const m = new T.Mesh(g, mat);
        m.position.copy(c);
        body.add(m);
        return { m, c, far: s.far, ax: new T.Vector3(...s.ax), an: s.an, ph: s.ph };
    });
}

/** A renderer on this canvas, as both eggs use it. */
export function rendererOn(T, canvas) {
    const ren = new T.WebGLRenderer({ canvas, alpha: true, antialias: true });
    ren.setPixelRatio(Math.min(devicePixelRatio, 2));
    ren.outputEncoding = T.sRGBEncoding;
    ren.debug.checkShaderErrors = false; // asking makes the page wait for the graphics card once more
    return ren;
}

/**
 * Draws the pieces of a scene one by one, unseen (one pixel), with a breath between two so that a tap gets through. The first time a material
 * is used the page waits for the graphics card; all of them in a row froze a new browser for half a second.
 */
export async function prepare(ren, scene, cam, pieces) {
    const breath = () => new Promise((r) => setTimeout(r));
    const were = pieces.map((p) => p.visible);
    ren.setSize(1, 1, false);
    pieces.forEach((p) => (p.visible = false));
    for (const p of pieces) {
        await breath();
        p.visible = true;
        ren.render(scene, cam);
        p.visible = false;
    }
    await breath();
    pieces.forEach((p, i) => (p.visible = were[i]));
}
