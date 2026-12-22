@extends('layouts.app')

@section('title', 'Settings · Vouchify')
@section('page', 'settings')

@push('assets')
    {{-- before shell.js: the "settings" component must exist when Alpine starts --}}
    @vite(['resources/js/settings.js', 'resources/css/lists.css', 'resources/css/requests.css', 'resources/css/settings.css'])
@endpush

@section('content')
    {{-- No data here: settings.js reads GET /api/settings. Edits stay in the page until Save, which sends one PUT /api/settings/{key} per changed value. --}}
    <div class="band">
        <div class="mod" x-data="settings">
            <div class="mh">
                <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h9M17 7h3M4 17h3M11 17h9M15 4.500v5M9 14.500v5"/></svg></span>
                <div>
                    <p class="bc"><a href="{{ route('home') }}" x-text="pages[0]?.label ?? 'Home'">Home</a><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg><span>Settings</span></p>
                    <h1>Settings</h1>
                    <p>How the system checks and approves claims. Changes apply when you save.</p>
                </div>
            </div>

            <div class="sl2">
                <nav class="snav" aria-label="Settings sections">
                    <template x-for="s in sections" :key="s.key">
                        <button type="button" :class="{ dirty: dirtySection(s.key) }" :aria-current="sec === s.key ? 'true' : null" @click="sec = s.key">
                            <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="s.icon"/></svg><span x-text="s.label"></span>
                        </button>
                    </template>
                </nav>

                <div class="sbody">
                    <p class="setnote" x-show="draft && !can.edit" x-cloak>
                        <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M2.500 12S6 5.500 12 5.500 21.500 12 21.500 12 18 18.500 12 18.500 2.500 12 2.500 12zM12 14.500a2.500 2.500 0 1 0 0-5 2.500 2.500 0 0 0 0 5z"/></svg>
                        Your role can view settings but not change them.
                    </p>

                    <fieldset class="bare" :disabled="!can.edit">
                        {{-- General: facts, nothing to change --}}
                        <section class="card ss" x-show="sec === 'general'" aria-labelledby="sh-general">
                            <div class="shd"><span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="sections[0].icon"/></svg></span><div><h2 id="sh-general">General</h2><p>How the system names itself and tells time.</p></div></div>
                            <div class="srow"><div><span class="sl">System name</span><small>Shown on the sign-in page and in emails.</small></div><div class="sc2"><span class="ro">Vouchify</span></div></div>
                            <div class="srow"><div><span class="sl">Time zone</span><small>Used for every date in the app and the logs.</small></div><div class="sc2"><span class="ro">Asia/Manila (UTC+8)</span></div></div>
                            <div class="srow"><div><span class="sl">Currency</span><small>Comes from the Shopify store.</small></div><div class="sc2"><span class="ro">Philippine peso (₱), 2 decimals</span></div></div>
                        </section>

                        {{-- Vouchers: how codes behave today, nothing to change --}}
                        <section class="card ss" x-show="sec === 'vouchers'" x-cloak aria-labelledby="sh-vouchers">
                            <div class="shd"><span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="sections[1].icon"/></svg></span><div><h2 id="sh-vouchers">Vouchers</h2><p>How an approved claim becomes a Shopify code.</p></div></div>
                            <div class="srow"><div><span class="sl">Code format</span><small>Built from the DR number. One voucher per DR.</small></div><div class="sc2"><span class="ro">MADBDR0000004902 → MAD004902</span></div></div>
                            <div class="srow"><div><span class="sl">Who can use it</span><small>Locked to their Shopify account, single use.</small></div><div class="sc2"><span class="ro">Only that customer, once</span></div></div>
                            <div class="srow"><div><span class="sl">Expires</span><small>Codes have no end date.</small></div><div class="sc2"><span class="ro">Never</span></div></div>
                            <div class="srow"><div><span class="sl">Combine with order discounts</span><small>A code can stack with store-wide sales.</small></div><div class="sc2"><span class="ro">Yes</span></div></div>
                        </section>

                        {{-- Approvals: the five values that can change --}}
                        <section class="card ss" x-show="sec === 'approvals'" x-cloak aria-labelledby="sh-approvals">
                            <div class="shd"><span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="sections[2].icon"/></svg></span><div><h2 id="sh-approvals">Approvals</h2><p>When a claim is approved on its own, and how it is checked against BOS.</p></div></div>
                            <template x-for="f in fields" :key="f.key">
                                <div class="srow" :class="{ sk: !draft }">
                                    <div>
                                        <label :for="'s-' + f.key" x-text="f.label"></label>
                                        <small x-text="f.help"></small>
                                        <small class="err" role="alert" x-text="errs[f.key]"></small>
                                    </div>
                                    <div class="sc2" x-show="draft">
                                        <template x-if="f.type === 'switch'">
                                            <input class="sw" type="checkbox" role="switch" :id="'s-' + f.key" :checked="draft?.[f.key]" @change="draft[f.key] = $event.target.checked">
                                        </template>
                                        <template x-if="f.type === 'peso'">
                                            <span class="fx"><i>₱</i><input :id="'s-' + f.key" type="text" inputmode="decimal" autocomplete="off" :value="draft?.[f.key]" @input="draft[f.key] = $event.target.value.trim()"></span>
                                        </template>
                                        <template x-if="f.type === 'days'">
                                            <span class="fx sf"><input :id="'s-' + f.key" type="text" inputmode="numeric" autocomplete="off" :value="draft?.[f.key]" @input="draft[f.key] = $event.target.value.trim()"><i>days</i></span>
                                        </template>
                                        <template x-if="f.type === 'times'">
                                            <span class="tchips" :id="'s-' + f.key">
                                                <template x-for="t in draft?.[f.key] ?? []" :key="t"><span class="chip"><span x-text="t"></span><button type="button" :aria-label="'Remove ' + t" @click="dropTime(f, t)">×</button></span></template>
                                                <input type="time" aria-label="Add a time" x-model="newTime" @change="addTime(f)">
                                            </span>
                                        </template>
                                    </div>
                                </div>
                            </template>
                            <div class="srow"><div><span class="sl">Confirmed BOS code needed to auto-approve</span><small>Always on. Stops a voucher going to the wrong account.</small></div><div class="sc2"><span class="lk"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M7 11V8a5 5 0 0 1 10 0v3M6 11h12v9H6z"/></svg>Always on</span></div></div>
                        </section>

                    </fieldset>

                    {{-- Connections: what the last runs say; nothing is called from this page. Outside the fieldset: Test needs settings.run, not settings.edit --}}
                    <section class="card ss" x-show="sec === 'connections'" x-cloak aria-labelledby="sh-connections">
                        <div class="shd"><span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="sections[3].icon"/></svg></span><div><h2 id="sh-connections">Connections</h2><p>Systems Vouchify reads from and writes to.</p></div></div>
                        <div class="conn">
                            <span class="pi"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 8h14l-1 12H6zM9 8V6a3 3 0 0 1 6 0v2"/></svg></span>
                            <div>
                                <p><b>Shopify</b><span class="st" :class="link(conn?.shopify?.last).cls" x-text="link(conn?.shopify?.last).text"></span></p>
                                <small><span x-text="conn?.shopify?.shop"></span> · Admin API <span x-text="conn?.shopify?.version"></span></small>
                                <p class="chips"><template x-for="c in conn?.shopify?.scopes ?? []" :key="c"><code x-text="c"></code></template></p>
                                <p class="mute sm" x-text="lastLine(conn?.shopify?.last)"></p>
                                <p class="mute sm">The access key renews itself every day. The client ID and secret stay on the server, never on this page.</p>
                            </div>
                            <button type="button" class="btn alt" x-show="can.run" x-cloak :disabled="!!busy.shopify" @click="test('shopify')" x-text="busy.shopify ? 'Testing…' : 'Test'">Test</button>
                        </div>
                        <div class="conn">
                            <span class="pi"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7l8-4 8 4v10l-8 4-8-4zM4 7l8 4 8-4M12 11v10"/></svg></span>
                            <div>
                                <p><b>ERP (BOS database)</b><span class="st" :class="link(conn?.erp?.last).cls" x-text="link(conn?.erp?.last).text"></span></p>
                                <small>Read only · net_delivered table</small>
                                <p class="mute sm" x-text="lastLine(conn?.erp?.last)"></p>
                                <p class="mute sm">Vouchify never writes to the ERP.</p>
                            </div>
                            <button type="button" class="btn alt" x-show="can.run" x-cloak :disabled="!!busy.erp" @click="test('erp')" x-text="busy.erp ? 'Testing…' : 'Test'">Test</button>
                        </div>
                        <div class="conn">
                            <span class="pi"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M8 7h8M8 12h8M8 17h5M5 3h14v18H5z"/></svg></span>
                            <div>
                                <p><b>BOS order API</b><span class="st s-review">Not set up</span></p>
                                <small>Finds the DR numbers behind a Shopify order</small>
                                <p class="mute sm">Until it is set up, staff type the DR number by hand.</p>
                            </div>
                        </div>
                    </section>

                    {{-- Background jobs --}}
                    <section class="card ss" x-show="sec === 'jobs'" x-cloak aria-labelledby="sh-jobs">
                        <div class="shd"><span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="sections[4].icon"/></svg></span><div><h2 id="sh-jobs">Background jobs</h2><p>Work Vouchify does on its own.</p></div></div>
                        <table class="mt jb">
                            <thead><tr><th>Job</th><th class="wh">Runs</th><th>Last run</th><th class="n"><span class="vh">Action</span></th></tr></thead>
                            <tbody>
                                <template x-for="j in jobs" :key="j.key">
                                    <tr>
                                        <td>
                                            <b x-text="j.name"></b>
                                            <small class="when" x-text="j.when"></small>
                                            <template x-if="j.switch">
                                                <label class="jo"><input class="sw" type="checkbox" role="switch" :checked="draft?.[j.switch]" :disabled="!can.edit" :aria-label="j.name + ' on or off'" @change="flipSheet(j, $event)"><span>On</span></label>
                                            </template>
                                            <small class="err" role="alert" x-show="j.switch" x-text="errs[j.switch]"></small>
                                        </td>
                                        <td class="d wh" x-text="j.when"></td>
                                        <td class="d">
                                            <template x-if="!j.recorded"><span>Not recorded</span></template>
                                            <template x-if="j.recorded && !j.last"><span>No run yet</span></template>
                                            <template x-if="j.last"><span><span x-text="ago(j.last.at)"></span> <span class="st" :class="runChip(j.last.status).cls" x-text="runChip(j.last.status).text"></span></span></template>
                                        </td>
                                        <td class="n">
                                            <button type="button" class="btn alt" x-show="can.run && j.runnable && (!j.switch || values?.[j.switch])" x-cloak :disabled="!!busy['job:' + j.key]" @click="runNow(j)" x-text="busy['job:' + j.key] ? 'Running…' : 'Run now'">Run now</button>
                                        </td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </section>

                    <div class="savebar" x-show="changed.length" x-cloak role="region" aria-label="Unsaved changes">
                        <span><b><span x-text="changed.length"></span> <span class="wd">unsaved </span><span x-text="changed.length === 1 ? 'change' : 'changes'"></span></b><small role="alert" x-text="saveErr"></small></span>
                        <button type="button" class="btn alt" :disabled="saving" @click="discard()">Discard</button>
                        <button type="button" class="btn" :disabled="saving" @click="save()" x-text="saving ? 'Saving…' : 'Save changes'">Save changes</button>
                    </div>
                </div>
            </div>

            <div class="toast" role="status" x-show="msg" x-cloak x-transition.opacity x-text="msg"></div>
        </div>
    </div>
@endsection
