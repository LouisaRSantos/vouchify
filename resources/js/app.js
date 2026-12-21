import Alpine from 'alpinejs';

const loadScript = (src) =>
    new Promise((resolve, reject) => {
        const s = document.createElement('script');
        s.src = src;
        s.async = true;
        s.fetchPriority = 'low';
        s.onload = resolve;
        s.onerror = () => reject(new Error('Could not load ' + src));
        document.head.append(s);
    });

// Cheap check, before spending 600 KB on three.js.
const hasWebGL = () => {
    try {
        const gl = document.createElement('canvas').getContext('webgl2') || document.createElement('canvas').getContext('webgl');
        gl?.getExtension('WEBGL_lose_context')?.loseContext();
        return !!gl;
    } catch {
        return false;
    }
};

/*
 * The login egg. The page and the form come first; the egg's space starts empty. The 3D egg starts loading at once,
 * at low priority, and fades in when ready. The flat SVG egg shows only as a fallback: no WebGL, a failed load, or
 * not ready within 4 s. Pattern: "Heavy visuals" in docs/design.md.
 */
Alpine.data('eggLoader', (threeUrl) => ({
    ready: false,
    flat: false,
    egg: null,

    async init() {
        if (!hasWebGL()) return (this.flat = true);

        const slow = setTimeout(() => (this.flat = !this.ready), 4000);
        try {
            // three must run first (egg3d uses its global), but both download in parallel
            const chunk = import('./egg3d.js');
            await loadScript(threeUrl);
            const { startLoginEgg } = await chunk;
            const still = matchMedia('(prefers-reduced-motion: reduce)').matches;
            this.egg = startLoginEgg(this.$refs.gl, this.$root, document.getElementById('stub'), still);
            requestAnimationFrame(() => (this.ready = true));
        } catch (error) {
            console.warn('3D egg unavailable, showing the flat egg.', error);
            this.flat = true;
        } finally {
            clearTimeout(slow);
        }
    },
}));

Alpine.start();
