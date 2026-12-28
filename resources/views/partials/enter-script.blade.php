{{-- Arriving from sign-in: the orange flood slides away (prototype "enter"). app.js sets vf-enter before it
     navigates; a Google sign-in arrives with #in. Runs in <head>, before first paint. Reduced motion: no orange at all. --}}
<script>
    if (sessionStorage.getItem('vf-enter') || location.hash === '#in') {
        sessionStorage.removeItem('vf-enter');
        if (!matchMedia('(prefers-reduced-motion: reduce)').matches) {
            document.documentElement.classList.add('entering');
        }
        if (location.hash === '#in') history.replaceState(null, '', location.pathname);
    }
</script>
