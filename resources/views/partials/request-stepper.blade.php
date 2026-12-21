<div class="stp" x-show="nav" x-cloak>
    <button type="button" :disabled="!nav?.newer" @click="go(nav.newer)" aria-label="Previous request"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M14.500 6l-6 6 6 6"/></svg><span>Previous</span></button>
    <span x-text="nav ? nav.pos + ' of ' + nav.total : ''"></span>
    <button type="button" :disabled="!nav?.older" @click="go(nav.older)" aria-label="Next request"><span>Next</span><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg></button>
</div>
