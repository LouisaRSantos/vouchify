@extends('layouts.app')

@section('title', 'API logs · Vouchify')
@section('page', 'api')

@push('assets')
    {{-- before shell.js: the "apiLogs" component must exist when Alpine starts. The list look is shared with Requests, Items and Audit logs; a
         request number opens the request popup, so the popup's script and styles come too. --}}
    @vite(['resources/js/api-logs.js', 'resources/js/request.js', 'resources/css/lists.css', 'resources/css/requests.css', 'resources/css/request.css', 'resources/css/items.css', 'resources/css/logs.css', 'resources/css/api-logs.css'])
@endpush

@section('content')
    {{-- No data here: api-logs.js reads GET /api/api-logs. Markup follows the prototype-v2 apiPage() (slice 24b; Retry is 24c). --}}
    <div class="band">
        <div class="mod apl" x-data="apiLogs">
            <div class="mh">
                <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M8 8l-4 4 4 4M16 8l4 4-4 4M13.500 5l-3 14"/></svg></span>
                <div>
                    <p class="bc"><a href="{{ route('home') }}" x-text="pages[0]?.label ?? 'Home'">Home</a><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg><span>API logs</span></p>
                    <h1>API logs</h1>
                    <p>Every call Vouchify makes to Shopify, the ERP, email and Google Drive. Keys and secrets are never stored here.</p>
                </div>
            </div>

            <div class="kpis" aria-live="polite">
                <div><small>Calls, last 24 h</small><b x-text="totals ? num(totals.calls) : ''">&nbsp;</b><span>all systems</span></div>
                <div><small>Failed, last 24 h</small><b :class="totals?.failed ? 'bad' : ''" x-text="totals ? num(totals.failed) : ''">&nbsp;</b><span x-text="totals ? (totals.failed ? 'see Errors' : 'all good') : ''">&nbsp;</span></div>
                <div><small>Average time</small><b x-text="totals ? num(totals.avg_ms) + ' ms' : ''">&nbsp;</b><span>per call</span></div>
                <div><small>BOS order API</small><b :class="bosApi ? '' : 'mute'" x-text="bosApi === null ? '' : bosApi ? 'On' : 'Off'">&nbsp;</b><span x-text="bosApi === null ? '' : bosApi ? 'last test is in Settings' : 'not set up yet'">&nbsp;</span></div>
            </div>

            <div class="card">
                <div class="cap afl">
                    <div class="find">
                        <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M11 4a7 7 0 1 0 .01 0M16 16l5 5"/></svg>
                        <input type="search" x-model="q" @input="search()" aria-label="Search call, code or request" placeholder="Search call, code or request" autocomplete="off">
                    </div>
                    <select aria-label="Period" x-model="period" @change="restart()">
                        <option value="1">Last 24 hours</option>
                        <option value="7">Last 7 days</option>
                        <option value="30">Last 30 days</option>
                        <option value="all">All time</option>
                    </select>
                    <div class="sg" role="group" aria-label="Filter calls">
                        <template x-for="c in chips" :key="c[0]">
                            <button type="button" :aria-pressed="system === c[0]" @click="pick(c[0])"><span x-text="c[1]"></span><i x-text="c[2] === null ? '' : num(c[2])"></i></button>
                        </template>
                    </div>
                </div>
                <table class="mt ap">
                    <thead><tr><th>Time</th><th>System</th><th>Call</th><th class="n">Result</th><th class="num n">Took</th><th class="n">Request</th></tr></thead>
                    <tbody>
                        <template x-for="i in (rows ? 0 : 8)" :key="i"><tr class="sk" aria-hidden="true"><td><i class="s"></i></td><td><i class="s"></i></td><td><i></i></td><td><i class="s"></i></td><td><i class="s"></i></td><td><i class="s"></i></td></tr></template>
                        <template x-for="a in drawn(rows)" :key="a.id">
                            <tr class="go" :class="a.ok ? '' : 'bad'" @click="open(a)">
                                <td class="wh"><b x-text="day(a.at)"></b><small x-text="clock(a.at)"></small></td>
                                <td><span class="sys"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="ICON[a.system]"/></svg><span x-text="SYSTEMS[a.system]"></span></span></td>
                                <td>
                                    <div class="who">
                                        <span>
                                            <button type="button" x-text="a.call"></button>
                                            <small class="code" x-text="a.endpoint"></small>
                                        </span>
                                    </div>
                                </td>
                                <td class="n"><span class="st" :class="a.ok ? 's-issued' : 's-returned'" x-text="result(a)"></span></td>
                                <td class="num n d"><span x-text="num(a.ms) + ' ms'"></span></td>
                                <td class="n d">
                                    <template x-if="a.request"><a class="vr" :href="'/requests/' + a.request.id" @click.stop="openRequest($event, a.request.id)" x-text="a.request.ticket"></a></template>
                                    <template x-if="!a.request"><span>–</span></template>
                                </td>
                            </tr>
                        </template>
                        <template x-if="rows && !rows.length">
                            <tr class="none"><td colspan="6">No calls match. Try a longer period or another filter.</td></tr>
                        </template>
                    </tbody>
                </table>
                <p class="err pad" role="alert" x-show="err" x-text="err"></p>
                <p class="ft afoot" role="status">
                    <span x-text="foot"></span>
                    <button class="btn alt sm" type="button" x-show="more" :disabled="busy" @click="showMore()">Show 50 more</button>
                </p>
            </div>

            {{-- One call: what was sent and what came back (masked when it was saved). --}}
            <dialog class="drawer" x-ref="drawer" aria-labelledby="api-h" @click="$event.target === $el && $el.close()" @close="cur = null; detail = null">
                <form novalidate @submit.prevent>
                    <div class="dh">
                        <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="cur ? ICON[cur.system] : ''"/></svg></span>
                        <h2 id="api-h" x-text="cur?.call ?? 'API call'">API call</h2>
                        <button type="button" @click="$refs.drawer.close()" aria-label="Close"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
                    </div>
                    <div class="fields" x-show="cur">
                        <div class="uhd">
                            <span class="pi"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="cur ? ICON[cur.system] : ''"/></svg></span>
                            <span><b x-text="cur ? SYSTEMS[cur.system] + ' · ' + full(cur.at) : ''"></b><small x-text="cur ? (cur.ok ? 'Succeeded' : 'Failed') + ' in ' + num(cur.ms) + ' ms' : ''"></small></span>
                        </div>
                        <dl class="kv">
                            <dt>Endpoint</dt><dd class="code" x-text="cur?.endpoint"></dd>
                            <dt>Result</dt><dd><span class="st" :class="cur?.ok ? 's-issued' : 's-returned'" x-text="cur ? result(cur) : ''"></span></dd>
                            <template x-if="cur?.request"><div class="kvr"><dt>Request</dt><dd><a :href="'/requests/' + cur.request.id" @click="openRequest($event, cur.request.id)" x-text="cur.request.ticket"></a></dd></div></template>
                        </dl>
                        <p class="note" x-show="detail?.user_errors"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12zM12 9a3 3 0 1 0 .01 0"/></svg><span>Shopify answered 200 but sent back userErrors, so Vouchify counts it as failed.</span></p>
                        <p class="err" role="alert" x-show="detailErr" x-text="detailErr"></p>
                        <template x-if="detail">
                            <div>
                                <h3 class="sub3">Sent</h3>
                                <pre class="js" x-text="json(detail.sent)"></pre>
                                <h3 class="sub3">Received</h3>
                                <pre class="js" x-text="json(detail.received)"></pre>
                            </div>
                        </template>
                        <p class="mute sm">Keys, secrets and full customer IDs are masked (•••) before a call is logged.</p>
                    </div>
                    <div class="foot"><button class="btn alt" type="button" @click="$refs.drawer.close()">Close</button></div>
                </form>
            </dialog>
        </div>
    </div>
    @include('partials.request-popup')
@endsection
