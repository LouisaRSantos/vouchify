{{-- Arriving from sign-in: the orange flood slides away (prototype "enter"). app.js sets vf-enter before it
     navigates; a Google sign-in arrives with #in. Runs in <head>, before first paint. --}}
<script>
    if (sessionStorage.getItem('vf-enter') || location.hash === '#in') {
        sessionStorage.removeItem('vf-enter');
        document.documentElement.className = 'entering';
        if (location.hash === '#in') history.replaceState(null, '', location.pathname);
    }
</script>
