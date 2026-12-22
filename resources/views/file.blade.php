@extends('layouts.app')

@php $fix = $fix ?? false; @endphp
@section('title', $fix ? 'Fix and resend · Vouchify' : 'File a request · Vouchify')
@section('page', $fix ? 'requests' : 'file')

@push('assets')
    {{-- before shell.js: the "filing" component must exist when Alpine starts --}}
    @vite(['resources/js/file.js', 'resources/css/lists.css', 'resources/css/file.css'])
@endpush

@section('content')
    {{-- No data here: file.js reads GET /api/requests/options (and, to fix a returned request, GET /api/requests/{id}). --}}
    <div class="band">
        <div class="mod" x-data="filing({ fix: {{ $fix ? 'true' : 'false' }} })">
            <div class="mh">
                <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg></span>
                <div>
                    @if ($fix)
                    <p class="bc"><a href="{{ route('home') }}" x-text="pages[0]?.label ?? 'Home'">Home</a><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg><a href="{{ route('requests.index') }}">Requests</a><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg><span>Fix and resend</span></p>
                    <h1>Fix and resend</h1>
                    <p>Update what was asked for. Everything else you entered is kept.</p>
                    @else
                    <p class="bc"><a href="{{ route('home') }}" x-text="pages[0]?.label ?? 'Home'">Home</a><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg><span>File a request</span></p>
                    <h1>File a voucher request</h1>
                    <p>File a broken or missing eggs claim for a customer. An account specialist then verifies it.</p>
                    @endif
                </div>
            </div>

            {{-- The form, and beside it on a wide screen the prototype's egg tray (#ptray): tapping eggs sets the pcs, typing marks them --}}
            <div class="fw"><div class="ftwo">
            <form class="sheet" novalidate @submit.prevent="send()" @input="err = ''" :aria-busy="!opts">
                <p class="err" role="alert" x-show="!opts && err" x-text="err"></p>
                <div class="form" :class="{ sk: !opts }">
                    <label for="f-order">Order reference
                        <input id="f-order" x-model="f.order" placeholder="CRS45500" autocapitalize="characters" autocomplete="off" required>
                        <small>The Shopify order the eggs came with.</small>
                    </label>
                    <label for="f-dr">DR number
                        <input id="f-dr" x-model="f.dr" placeholder="MADBDR0000037690" autocapitalize="characters" autocomplete="off" required>
                        <small>At the top of the delivery receipt. A DR can only be filed once.</small>
                    </label>
                    <label for="f-date">Delivery date
                        <input id="f-date" type="date" x-model="f.date" :max="opts?.today" required>
                    </label>
                    <div>
                        <label for="f-pcs">How many pcs?</label>
                        <div class="qty">
                            <button type="button" @click="step(-1)" aria-label="One less">−</button>
                            <input id="f-pcs" type="number" inputmode="numeric" min="1" step="1" x-model="f.pcs" required>
                            <button type="button" @click="step(1)" aria-label="One more">+</button>
                        </div>
                    </div>
                    {{-- The customer (slice 4e): one full-width field. Search the customer list; a pick becomes a card with the email in it.
                         "+ Add a new customer" (last row of the list; the Shopify list is read nightly) turns it into typed name and email. --}}
                    <div class="w cust" @keydown.escape="cOpen = false" @focusout="$el.contains($event.relatedTarget) || (cOpen = false)">
                        <template x-if="!addNew">
                            <div>
                                <label for="f-cust">Customer</label>
                                {{-- picked: the card --}}
                                <div class="pkd" x-show="picked">
                                    <i class="ava" x-text="initials(picked?.name ?? '')"></i>
                                    <div>
                                        <b x-text="picked?.name"></b>
                                        <small><span x-text="picked?.email"></span><span class="sc ids" x-show="picked?.store_code" x-text="picked?.store_code"></span></small>
                                    </div>
                                    <button type="button" class="btn alt" @click="clearPick()">Change</button>
                                </div>
                                {{-- not picked: the search box and its list --}}
                                <div class="combo" x-show="!picked">
                                    <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M11 4a7 7 0 1 0 .01 0M16 16l5 5"/></svg>
                                    <input id="f-cust" x-ref="cust" x-model="cq" @input="typed()" @focus="cOpen = cDone"
                                           @keydown.arrow-down.prevent="move(1)" @keydown.arrow-up.prevent="move(-1)" @keydown.enter="enter($event)"
                                           role="combobox" :aria-expanded="String(cOpen)" aria-controls="cust-list" aria-autocomplete="list"
                                           :aria-activedescendant="cOpen ? (cI < hits.length ? 'cust-' + hits[cI].id : 'cust-add') : null"
                                           placeholder="Search a name, email or store code" autocomplete="off">
                                    <button type="button" class="clr" x-show="cq" @click="clearSearch()" aria-label="Clear the search">✕</button>
                                    <ul id="cust-list" role="listbox" aria-label="Customers" x-show="cOpen" x-cloak>
                                        <template x-for="(c, i) in hits" :key="c.id">
                                            <li role="option" :id="'cust-' + c.id" :aria-selected="i === cI" @mousedown.prevent="pick(c)" @mousemove="cI = i">
                                                <i class="ava" x-text="initials(c.name)"></i>
                                                <span class="t"><b x-html="hl(c.name)"></b><small x-html="hl(c.email)"></small></span>
                                                <span class="sc ids" x-show="c.store_code" x-html="hl(c.store_code ?? '')"></span>
                                            </li>
                                        </template>
                                        <li class="none" x-show="!hits.length">No customer matches “<span x-text="cq.trim()"></span>”.</li>
                                        <li role="option" id="cust-add" class="add" :aria-selected="cI === hits.length" @mousedown.prevent="startNew()" @mousemove="cI = hits.length">
                                            <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg><span>Add a new customer</span>
                                        </li>
                                    </ul>
                                </div>
                                <small x-show="!picked">Type at least 2 letters. The email comes with the customer you pick.</small>
                            </div>
                        </template>
                        {{-- a customer not in the list yet: typed, as before --}}
                        <template x-if="addNew">
                            <div class="newc">
                                <label for="f-name">Customer name
                                    <input id="f-name" x-ref="name" x-model="f.name" autocomplete="off" required>
                                </label>
                                <label for="f-email">Customer email
                                    <input id="f-email" type="email" x-model="f.email" autocomplete="off" required>
                                    <small>The email used in Shopify.</small>
                                </label>
                                <small class="w"><button type="button" class="lk" @click="backToList()">Back to the customer list</button></small>
                            </div>
                        </template>
                    </div>
                    <fieldset class="w">
                        <legend class="lab">What went wrong?</legend>
                        <div class="seg">
                            <template x-for="t in opts?.issue_types ?? []" :key="t.id">
                                <label><input type="radio" name="issue" :value="t.id" x-model.number="f.issue"><span x-text="t.name"></span></label>
                            </template>
                        </div>
                    </fieldset>
                    <label class="w" for="f-as">Account specialist
                        <select id="f-as" x-model="f.as">
                            <option value="">Not chosen yet</option>
                            <template x-for="s in opts?.specialists ?? []" :key="s.id"><option :value="s.id" x-text="s.name" :selected="String(s.id) === String(f.as)"></option></template>
                        </select>
                    </label>
                    {{-- Proof: the files are scaled down in the browser and sent one by one after the request is filed (file.js) --}}
                    @unless ($fix)
                    <div class="w">
                        <span class="lab">Proof</span>
                        <div class="drop" :class="{ over }" @dragover.prevent="over = true" @dragleave="over = false" @drop.prevent="over = false; add($event.dataTransfer.files)">
                            <b>Add photos or a PDF</b>
                            <p class="hint">Show the broken or missing eggs, and the signed DR. Up to 6 files, 2 MB each.</p>
                            <input type="file" accept="image/*,application/pdf" multiple aria-label="Add proof files" @change="add($event.target.files).then(() => $event.target.value = '')">
                        </div>
                        <div class="proofs" x-show="files.length" x-cloak>
                            <template x-for="(p, i) in files" :key="p.url">
                                <div class="pf">
                                    <template x-if="!p.pdf"><img :src="p.url" alt=""></template>
                                    <template x-if="p.pdf"><div class="ph">PDF</div></template>
                                    <span x-text="p.name"></span>
                                    <button type="button" class="x" @click="drop(i)" :aria-label="'Remove ' + p.name">✕</button>
                                </div>
                            </template>
                        </div>
                    </div>
                    @endunless
                    <label class="w" for="f-notes">
                        <span x-text="needsNotes ? 'Describe the issue' : 'Notes'">Notes</span> <small x-show="!needsNotes">(optional)</small>
                        <textarea id="f-notes" rows="3" x-model="f.notes" maxlength="2000"></textarea>
                    </label>
                </div>
                <p class="err" role="alert" x-show="opts && err" x-text="err"></p>
                <button class="btn wide" type="submit" :disabled="busy || !opts || locked">{{ $fix ? 'Resend request' : 'Send request' }}</button>
            </form>
            <aside class="fside" x-show="opts" x-cloak>
                <div id="ptray">
                    <h2 x-text="'Tap the ' + trayWord + ' eggs'"></h2>
                    <div class="tray" role="group" aria-label="Tray of 30 eggs">
                        <template x-for="i in 30" :key="i">
                            <button type="button" class="cup" tabindex="-1" :aria-label="'Egg ' + i" :aria-pressed="String(hit.includes(i - 1))"
                                    :class="{ gone: hit.includes(i - 1) && trayKind === 'missing' }" @click="tap(i - 1, $el)">
                                <svg viewBox="0 0 60 72" aria-hidden="true"><use :href="hit.includes(i - 1) && trayKind !== 'missing' ? '#e-broken' : '#e-ok'"/></svg>
                            </button>
                        </template>
                    </div>
                    <div class="row sp"><p x-text="trayNote"></p><button type="button" class="btn alt" x-show="hit.length >= 30" @click="nextTray()">Next tray</button></div>
                </div>
            </aside>
            </div></div>

            {{-- Sending, then the result. It can't be closed while sending. --}}
            <dialog class="pop" x-ref="pop" :class="pop" aria-labelledby="pop-h" aria-describedby="pop-p"
                    @cancel="pop === 'busy' && $event.preventDefault()" @close="popClosed()">
                <div class="pe" aria-hidden="true">
                    <i class="ring"></i>
                    <svg class="egg" viewBox="0 0 60 72"><circle cx="30" cy="36" r="26" fill="#ff9a00"/><path d="M56 36A26 26 0 0 1 10 52.600 26 26 0 0 0 51.500 21.500 26 26 0 0 1 56 36Z" fill="#e98300"/><ellipse cx="19" cy="25" rx="3.200" ry="6" transform="rotate(40 19 25)" fill="#ffc877"/></svg>
                    <svg class="mk ok" viewBox="0 0 24 24"><path d="M6 12.500l4 4L18 8"/></svg>
                    <svg class="mk no" viewBox="0 0 24 24"><path d="M8 8l8 8M16 8l-8 8"/></svg>
                </div>
                <div class="pt" role="status" aria-live="polite">
                    <template x-if="pop === 'busy'"><div><h2 id="pop-h">Sending…</h2><p id="pop-p" class="mute" x-text="up || (fix ? 'Sending the request again' : 'Filing the request')">Filing the request</p></div></template>
                    <template x-if="pop === 'part'">
                        <div>
                            <h2 id="pop-h">Filed, but not all photos went</h2>
                            <p class="tk" x-text="done?.ticket"></p>
                            <p id="pop-p" class="mute"><span x-text="failed + (failed === 1 ? ' photo' : ' photos')"></span> did not upload. <span x-text="err"></span></p>
                        </div>
                    </template>
                    <template x-if="pop === 'ok'">
                        <div>
                            <h2 id="pop-h" x-text="fix ? 'Request sent again' : 'Request filed'">Request filed</h2>
                            <p class="tk" x-text="done?.ticket"></p>
                            <p id="pop-p" class="mute">For <b x-text="done?.customer"></b>. It is now waiting to be verified.</p>
                        </div>
                    </template>
                    <template x-if="pop === 'no'"><div><h2 id="pop-h">Not sent</h2><p id="pop-p" x-text="err"></p></div></template>
                </div>
                <div class="acts">
                    <template x-if="pop === 'ok' && pages.some((p) => p.key === 'requests')"><a class="btn" href="{{ route('requests.index') }}">See requests</a></template>
                    <template x-if="pop === 'ok' && !fix"><button class="btn alt" type="button" @click="closePop()">File another</button></template>
                    <template x-if="pop === 'ok' && fix"><a class="btn alt" :href="'/requests/' + id">See this request</a></template>
                    <template x-if="pop === 'no'"><button class="btn" type="button" @click="closePop()">Fix it</button></template>
                    <template x-if="pop === 'part'"><button class="btn" type="button" @click="retry()">Try again</button></template>
                    <template x-if="pop === 'part'"><button class="btn alt" type="button" @click="closePop()">Carry on without</button></template>
                </div>
            </dialog>
        </div>
    </div>
@endsection
