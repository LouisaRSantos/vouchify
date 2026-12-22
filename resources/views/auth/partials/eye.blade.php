<button type="button" class="eye" @click="show = !show" :aria-label="show ? 'Hide password' : 'Show password'" :aria-pressed="show">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>
        <path x-show="show" d="M3 3l18 18"/>
    </svg>
</button>
