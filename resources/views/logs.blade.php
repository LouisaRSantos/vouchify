@extends('layouts.app')

@section('title', 'Audit logs · Vouchify')
@section('page', 'logs')

@push('assets')
    {{-- before shell.js: the "auditLog" component must exist when Alpine starts. The list look is shared with Requests and Items; a
         request number opens the request popup, so the popup's script and styles come too. --}}
    @vite(['resources/js/logs.js', 'resources/js/request.js', 'resources/css/lists.css', 'resources/css/requests.css', 'resources/css/request.css', 'resources/css/items.css', 'resources/css/logs.css'])
@endpush

@section('content')
    {{-- No data here: logs.js reads GET /api/logs. Markup follows the prototype-v2 auditPage() (slice 23a; Export CSV is 23b). --}}
    <div class="band">
        <div class="mod" x-data="auditLog">
            <div class="mh">
                <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 7v5l3 2M12 3a9 9 0 1 0 .01 0"/></svg></span>
                <div>
                    <p class="bc"><a href="{{ route('home') }}" x-text="pages[0]?.label ?? 'Home'">Home</a><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg><span>Audit logs</span></p>
                    <h1>Audit logs</h1>
                    <p>Every change: who made it, what changed and when. Entries can’t be edited or removed.</p>
                </div>
            </div>

            <div class="kpis" aria-live="polite">
                <div><small>Changes today</small><b x-text="totals ? num(totals.today) : ''">&nbsp;</b><span>all sources</span></div>
                <div><small>By people</small><b x-text="totals ? num(totals.people) : ''">&nbsp;</b><span>today</span></div>
                <div><small>By the system</small><b x-text="totals ? num(totals.system) : ''">&nbsp;</b><span>Shopify, email, ERP</span></div>
                <div><small>Admin changes</small><b x-text="totals ? num(totals.week) : ''">&nbsp;</b><span>users, roles, settings · 7 days</span></div>
            </div>

            <div class="card">
                <div class="cap afl">
                    <div class="find">
                        <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M11 4a7 7 0 1 0 .01 0M16 16l5 5"/></svg>
                        <input type="search" x-model="q" @input="search()" aria-label="Search person, action or request number" placeholder="Search person, action or request number" autocomplete="off">
                    </div>
                    <select aria-label="Who" x-model="who" @change="restart()" @focus.once="loadPeople()">
                        <option value="">Everyone</option>
                        <option value="people">People only</option>
                        <option value="system">System only</option>
                        <template x-if="people.length">
                            <optgroup label="Person"><template x-for="p in people" :key="p.id"><option :value="String(p.id)" x-text="p.name"></option></template></optgroup>
                        </template>
                    </select>
                    <select aria-label="Period" x-model="period" @change="restart()">
                        <option value="today">Today</option>
                        <option value="7">Last 7 days</option>
                        <option value="30">Last 30 days</option>
                        <option value="all">All time</option>
                    </select>
                    <div class="sg" role="group" aria-label="Kind of change">
                        <template x-for="c in chips" :key="c[0]">
                            <button type="button" :aria-pressed="kind === c[0]" @click="pick(c[0])"><span x-text="c[1]"></span><i x-text="c[2] === null ? '' : num(c[2])"></i></button>
                        </template>
                    </div>
                </div>
                <table class="mt al">
                    <thead><tr><th>When</th><th>Who</th><th>What happened</th><th class="n">Kind</th><th class="n"><span class="vh">Open</span></th></tr></thead>
                    <tbody>
                        <template x-for="i in (rows ? 0 : 8)" :key="i"><tr class="sk" aria-hidden="true"><td><i class="s"></i></td><td><i></i></td><td><i></i></td><td><i class="s"></i></td><td></td></tr></template>
                        <template x-for="e in drawn(rows)" :key="e.entry">
                            <tr class="go" @click="open(e)">
                                <td class="wh"><b x-text="day(e.at)"></b><small x-text="clock(e.at)"></small></td>
                                <td>
                                    <div class="act">
                                        <template x-if="e.who.type === 'person'"><i class="ava" x-text="initials(e.who.name)"></i></template>
                                        <template x-if="e.who.type !== 'person'"><span class="pi sysi"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="e.who.type === 'guest' ? PERSON : ICON.system"/></svg></span></template>
                                        <span><b x-text="whoName(e)"></b><small x-text="whoRole(e)"></small></span>
                                    </div>
                                </td>
                                <td>
                                    <div class="who">
                                        <span>
                                            <button type="button" x-text="e.action"></button>
                                            <template x-if="e.request"><a class="vr" :href="'/requests/' + e.request.id" @click.stop="openRequest($event, e.request.id)" x-text="e.request.ticket"></a></template>
                                            <small x-show="blurb(e)" x-text="blurb(e)"></small>
                                        </span>
                                    </div>
                                </td>
                                <td class="n"><span class="kc" :class="'k-' + e.kind"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="ICON[e.kind]"/></svg><span x-text="KINDS[e.kind]"></span></span></td>
                                <td class="n"><span class="pen"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg></span></td>
                            </tr>
                        </template>
                        <template x-if="rows && !rows.length">
                            <tr class="none"><td colspan="5">Nothing matches. Try a longer period or another filter.</td></tr>
                        </template>
                    </tbody>
                </table>
                <p class="err pad" role="alert" x-show="err" x-text="err"></p>
                <p class="ft afoot" role="status">
                    <span x-text="foot"></span>
                    <button class="btn alt sm" type="button" x-show="more" :disabled="busy" @click="showMore()">Show 50 more</button>
                </p>
            </div>

            {{-- One entry: who, when, what, and the Before / After table built from the entry's meta. --}}
            <dialog class="drawer" x-ref="drawer" aria-labelledby="log-h" @click="$event.target === $el && $el.close()" @close="cur = null">
                <form novalidate @submit.prevent>
                    <div class="dh">
                        <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="cur ? ICON[cur.kind] : ''"/></svg></span>
                        <h2 id="log-h">Audit entry</h2>
                        <button type="button" @click="$refs.drawer.close()" aria-label="Close"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
                    </div>
                    <div class="fields" x-show="cur">
                        <div class="uhd">
                            <template x-if="cur?.who.type === 'person'"><i class="ava" x-text="initials(cur.who.name)"></i></template>
                            <template x-if="cur && cur.who.type !== 'person'"><span class="pi sysi"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="cur.who.type === 'guest' ? PERSON : ICON.system"/></svg></span></template>
                            <span><b x-text="cur ? whoName(cur) : ''"></b><small x-text="cur ? (cur.who.type === 'person' ? [cur.who.role, cur.who.email].filter(Boolean).join(' · ') : cur.who.type === 'system' ? 'Done by the system' : 'Not signed in') : ''"></small></span>
                        </div>
                        <dl class="kv">
                            <dt>When</dt><dd x-text="cur ? full(cur.at) : ''"></dd>
                            <dt>Kind</dt><dd><span class="kc" :class="cur ? 'k-' + cur.kind : ''"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="cur ? ICON[cur.kind] : ''"/></svg><span x-text="cur ? KINDS[cur.kind] : ''"></span></span></dd>
                            <dt>Action</dt><dd x-text="cur?.action"></dd>
                            <template x-if="cur?.request"><div class="kvr"><dt>Request</dt><dd><a :href="'/requests/' + cur.request.id" @click="openRequest($event, cur.request.id)" x-text="cur.request.ticket"></a></dd></div></template>
                            <template x-if="cur?.note"><div class="kvr"><dt>Note</dt><dd x-text="cur.note"></dd></div></template>
                            <template x-for="d in cur?.details ?? []" :key="d[0]"><div class="kvr"><dt x-text="label(d[0])"></dt><dd x-text="d[1]"></dd></div></template>
                        </dl>
                        <template x-if="cur?.changes.length">
                            <div>
                                <h3 class="sub3">What changed</h3>
                                <table class="dif">
                                    <thead><tr><th>Field</th><th>Before</th><th>After</th></tr></thead>
                                    <tbody><template x-for="c in cur.changes" :key="c[0]"><tr><td x-text="label(c[0])"></td><td><del x-text="c[1]"></del></td><td><ins x-text="c[2]"></ins></td></tr></template></tbody>
                                </table>
                            </div>
                        </template>
                        <p class="note"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M7 11V8a5 5 0 0 1 10 0v3M6 11h12v9H6z"/></svg><span>Entry <b x-text="cur?.entry"></b>. Audit entries can’t be edited or removed, not even by admins.</span></p>
                    </div>
                    <div class="foot"><button class="btn alt" type="button" @click="$refs.drawer.close()">Close</button></div>
                </form>
            </dialog>
        </div>
    </div>
    @include('partials.request-popup')
@endsection
