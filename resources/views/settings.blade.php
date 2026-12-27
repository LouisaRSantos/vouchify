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
                        {{-- General: facts, and the one value that can change (how long an invite link works) --}}
                        <template x-if="sec === 'general'">
                        <section class="card ss" aria-labelledby="sh-general">
                            <div class="shd"><span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="sections[0].icon"/></svg></span><div><h2 id="sh-general">General</h2><p>How the system names itself and tells time, and how long invite links last.</p></div></div>
                            <div class="srow"><div><span class="sl">System name</span><small>Shown on the sign-in page and in emails.</small></div><div class="sc2"><span class="ro">Vouchify</span></div></div>
                            <div class="srow"><div><span class="sl">Time zone</span><small>Used for every date in the app and the logs.</small></div><div class="sc2"><span class="ro">Asia/Manila (UTC+8)</span></div></div>
                            <div class="srow"><div><span class="sl">Currency</span><small>Comes from the Shopify store.</small></div><div class="sc2"><span class="ro">Philippine peso (₱), 2 decimals</span></div></div>
                            @include('partials.setting-fields', ['sec' => 'general'])
                        </section>
                        </template>

                        {{-- Vouchers: how codes behave today, nothing to change --}}
                        <template x-if="sec === 'vouchers'">
                        <section class="card ss" aria-labelledby="sh-vouchers">
                            <div class="shd"><span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="sections[1].icon"/></svg></span><div><h2 id="sh-vouchers">Vouchers</h2><p>How an approved claim becomes a Shopify code.</p></div></div>
                            <div class="srow"><div><span class="sl">Code format</span><small>Built from the DR number. One voucher per DR.</small></div><div class="sc2"><span class="ro">MADBDR0000004902 → MAD004902</span></div></div>
                            <div class="srow"><div><span class="sl">Who can use it</span><small>Locked to their Shopify account, single use.</small></div><div class="sc2"><span class="ro">Only that customer, once</span></div></div>
                            <div class="srow"><div><span class="sl">Expires</span><small>Codes have no end date.</small></div><div class="sc2"><span class="ro">Never</span></div></div>
                            <div class="srow"><div><span class="sl">Combine with order discounts</span><small>A code can stack with store-wide sales.</small></div><div class="sc2"><span class="ro">Yes</span></div></div>
                        </section>
                        </template>

                        {{-- Approvals: the five values that can change --}}
                        <template x-if="sec === 'approvals'">
                        <section class="card ss" aria-labelledby="sh-approvals">
                            <div class="shd"><span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="sections[2].icon"/></svg></span><div><h2 id="sh-approvals">Approvals</h2><p>When a claim is approved on its own, and how it is checked against BOS.</p></div></div>
                            @include('partials.setting-fields', ['sec' => 'approvals'])
                            <div class="srow"><div><span class="sl">Confirmed BOS code needed to auto-approve</span><small>Always on. Stops a voucher going to the wrong account.</small></div><div class="sc2"><span class="lk"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M7 11V8a5 5 0 0 1 10 0v3M6 11h12v9H6z"/></svg>Always on</span></div></div>
                        </section>
                        </template>

                    </fieldset>

                    {{-- Connections: what the last runs say; nothing is called from this page. Outside the fieldset: Test needs settings.run, not settings.edit --}}
                    <template x-if="sec === 'connections'">
                    <section class="card ss" aria-labelledby="sh-connections">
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
                                <p><b>BOS order API</b><span class="st" :class="conn?.bos_api?.set === false ? 's-review' : link(conn?.bos_api?.last).cls" x-text="conn?.bos_api?.set === false ? 'Not set up' : link(conn?.bos_api?.last).text"></span></p>
                                <small>Read only · remittance advice, by order number</small>
                                <p class="mute sm" x-text="conn?.bos_api?.set === false ? 'Its address and key are not in the server settings yet.' : lastLine(conn?.bos_api?.last)"></p>
                                <p class="mute sm">Finds the DR numbers behind a Shopify order. The key stays on the server, never on this page.</p>
                            </div>
                            <button type="button" class="btn alt" x-show="can.run && conn?.bos_api?.set" x-cloak :disabled="!!busy.bos_api" @click="test('bos_api')" x-text="busy.bos_api ? 'Testing…' : 'Test'">Test</button>
                        </div>
                    </section>
                    </template>

                    {{-- Background jobs --}}
                    <template x-if="sec === 'jobs'">
                    <section class="card ss" aria-labelledby="sh-jobs">
                        <div class="shd"><span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="sections[4].icon"/></svg></span><div><h2 id="sh-jobs">Background jobs</h2><p>Work Vouchify does on its own.</p></div></div>
                        @include('partials.setting-fields', ['sec' => 'jobs'])
                        <div class="srow"><div><span class="sl">Shopify lets the sync read</span><small x-text="conn?.shopify?.all_orders === false ? 'Older orders need the read_all_orders scope on the Shopify app (docs/shopify.md). Test Shopify again after adding it.' : 'From the latest Test on Connections, Shopify.'"></small></div><div class="sc2"><span class="ro" x-text="reach"></span></div></div>
                        <table class="mt jb">
                            <thead><tr><th>Job</th><th class="wh">Runs</th><th>Last run</th><th class="n"><span class="vh">Action</span></th></tr></thead>
                            <tbody>
                                <template x-for="j in jobs" :key="j.key">
                                    <tr>
                                        <td>
                                            <b x-text="j.name"></b>
                                            <small class="when" x-text="whenOf(j)"></small>
                                            <template x-if="j.switch">
                                                <label class="jo"><input class="sw" type="checkbox" role="switch" :checked="draft?.[j.switch]" :disabled="!can.edit" :aria-label="j.name + ' on or off'" @change="flip(j, $event)"><span>On</span></label>
                                            </template>
                                            <small class="err" role="alert" x-show="j.switch" x-text="errs[j.switch]"></small>
                                        </td>
                                        <td class="d wh" x-text="whenOf(j)"></td>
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
                    </template>

                    <div class="savebar" x-show="changed.length" x-cloak role="region" aria-label="Unsaved changes">
                        <span><b><span x-text="changed.length"></span> <span class="wd">unsaved </span><span x-text="changed.length === 1 ? 'change' : 'changes'"></span></b><small role="alert" x-text="saveErr"></small></span>
                        <button type="button" class="btn alt" :disabled="saving" @click="discard()">Discard</button>
                        <button type="button" class="btn" :disabled="saving" @click="save()" x-text="saving ? 'Saving…' : 'Save changes'">Save changes</button>
                    </div>
                </div>
            </div>

            {{-- Turning test email on: the address, and what to remember (docs/rules.md, Test email) --}}
            <dialog class="menu inst tmd" x-ref="tm" aria-labelledby="tm-h" @click="$event.target === $el && $el.close()">
                <form class="np tmail" @submit.prevent="testOn()">
                    <h2 id="tm-h">Send all emails to a test address?</h2>
                    <label>Test address
                        <input type="email" required autocomplete="off" spellcheck="false" placeholder="name@example.com" x-model.trim="tmTo">
                    </label>
                    <ul>
                        <li>Customers and staff get <b>no emails</b> while this is on, not even password or sign-in codes. All of them go to this address.</li>
                        <li>Those emails are not sent again later. For a voucher, use <b>Resend email</b>.</li>
                        <li>History and logs will still say the customer was emailed.</li>
                        <li>Voucher codes are still real in Shopify.</li>
                        <li><b>Turn it off</b> before real customers use Vouchify.</li>
                    </ul>
                    <button class="btn" type="submit">Turn on</button>
                    <button class="btn alt" type="button" @click="$refs.tm.close()">Cancel</button>
                </form>
            </dialog>

            <div class="toast" role="status" x-show="msg" x-cloak x-transition.opacity x-text="msg"></div>
        </div>
    </div>
@endsection
