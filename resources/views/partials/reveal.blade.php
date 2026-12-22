{{--
    The crack-the-egg reveal (slice 32c): the prototype's crack() dialog. No data here: reveal.js asks GET /api/my/vouchers when the
    egg is tapped, and draws the codes. data-three is the self-hosted three.js, loaded at low priority once the page has its data.
--}}
<dialog class="reveal" id="reveal" data-three="{{ asset('vendor/three-r128/three.min.js') }}" x-data :class="{ out: $store.reveal.out }"
        aria-label="Your vouchers" @click="$event.target === $el && $el.close()" @close="$store.reveal.closed()">
    <div class="stage">
        <svg viewBox="0 0 100 100" aria-hidden="true" x-show="$store.reveal.flat" x-cloak><use href="#mark"/></svg>
    </div>
    <div class="tell">
        <template x-if="$store.reveal.err"><b x-text="$store.reveal.err"></b></template>
        <template x-if="!$store.reveal.err">
            <div><b x-text="$store.reveal.count + ($store.reveal.count === 1 ? ' voucher inside' : ' vouchers inside')"></b><span>Tap to open faster</span></div>
        </template>
    </div>
    <button class="shut" type="button" aria-label="Close" @click="$el.closest('dialog').close()">
        <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>
    </button>
    <div class="loot">
        <header>
            <p x-text="$store.reveal.count === 1 ? '1 voucher ready to use' : $store.reveal.count + ' vouchers ready to use'"></p>
            <p class="big" x-text="$store.reveal.shown"></p>
            <p class="mute">Tap a voucher to copy its code, then paste it at checkout.</p>
            <a class="link" href="/my-vouchers">See all vouchers</a>
        </header>
        <ul>
            <template x-for="(v, i) in $store.reveal.items" :key="v.id">
                <li :style="'--i:' + Math.min(i, 6)">
                    <button class="tk" type="button" @click="$store.reveal.copy(v.code)" :aria-label="'Copy ' + v.code">
                        <span><small x-text="$store.reveal.detail(v)"></small><b x-text="$store.reveal.peso(v.amount)"></b><em x-text="v.code"></em></span>
                        <span x-html="$store.reveal.copied === v.code ? 'Copied' : 'Copy<br>code'"></span>
                    </button>
                </li>
            </template>
        </ul>
    </div>
</dialog>
<div id="rv-toast" popover="manual" role="status" x-data x-text="$store.reveal.msg"></div>
