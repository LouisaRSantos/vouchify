@extends('layouts.app')

@section('title', 'Roles · Vouchify')
@section('page', 'roles')

@push('assets')
    {{-- before shell.js: the "roles" component must exist when Alpine starts. Header and switches are shared with Users. --}}
    @vite(['resources/js/roles.js', 'resources/css/lists.css', 'resources/css/users.css', 'resources/css/roles.css'])
@endpush

@section('content')
    {{-- No data here: roles.js reads GET /api/roles. Markup follows the prototype-v2 rolesPage2() (slice 22a). --}}
    <div class="band">
        <div class="mod" x-data="roles">
            <div class="mh">
                <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l7.5 3v5.5c0 4.700-3.200 8.300-7.500 9.700-4.300-1.400-7.500-5-7.500-9.700V6zM9 12l2.200 2.200L15.500 10"/></svg></span>
                <div>
                    <p class="bc"><a href="{{ route('home') }}" x-text="pages[0]?.label ?? 'Home'">Home</a><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg><span>Roles</span></p>
                    <h1>Roles and permissions</h1>
                    <p>Pick a role, then choose what it can view, add and edit on each page. Changes apply right away.</p>
                </div>
            </div>

            <p class="mute" x-show="!roles">Loading.</p>

            <div class="rl2" x-show="roles" x-cloak>
                <nav class="card rlist" aria-label="Roles">
                    <template x-for="r in roles ?? []" :key="r.id">
                        <button type="button" @click="sel = r.id" :aria-pressed="sel === r.id">
                            <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="roleIcon(r)"/></svg></span>
                            <span><b x-text="r.name"></b><small x-text="r.people.toLocaleString() + ' ' + noun(r) + ' · ' + pageCount(r)"></small></span>
                            <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg>
                        </button>
                    </template>
                </nav>

                <section class="card rdet" x-show="cur" aria-labelledby="rh">
                    <div class="rhd">
                        <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="cur && roleIcon(cur)"/></svg></span>
                        <div><h2 id="rh" x-text="cur?.name"></h2><p x-text="cur?.description"></p></div>
                        <a class="btn alt" :href="cur?.staff ? '/users?role=' + cur?.code : '/customers'">
                            <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 11a3.5 3.5 0 1 0-.01 0M2.500 20c0-4 3-6 6.500-6s6.500 2 6.500 6M16 4.500a3.500 3.500 0 0 1 0 6.500M18 14c2.500.700 3.500 3 3.500 6"/></svg><span x-text="cur ? cur.people.toLocaleString() + ' ' + noun(cur) : ''"></span>
                        </a>
                    </div>
                    <div class="legend">
                        <span><b>View</b> opens the page</span><span><b>Add</b> creates new records</span><span><b>Edit</b> changes existing ones</span>
                        <span class="nodel"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M7.500 11V8a4.500 4.500 0 0 1 9 0v3M5.500 11h13v9.500h-13zM12 15v2"/></svg><b>No delete.</b> Records are turned off or closed, so history stays.</span>
                    </div>
                    <p class="note rnote" x-show="!can.edit"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12zM12 9a3 3 0 1 0 .01 0"/></svg>Your role can view permissions but not change them.</p>

                    <div class="rsrch">
                        <label class="find"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M11 4a7 7 0 1 0 .01 0M16 16l5 5"/></svg><span class="sr">Search pages or actions</span>
                            <input type="search" x-model="q" placeholder="Search pages or actions, like “export” or “approve”" autocomplete="off">
                        </label>
                    </div>
                    <p class="rnone" x-show="none">No page or action matches “<b x-text="q.trim()"></b>”.</p>

                    <template x-for="g in groups" :key="g.name">
                        <div class="gwrap" x-show="!q.trim() || shown(g).length">
                            <div class="pgh gh2"><h3 x-text="g.name"></h3></div>
                            <p class="staff" x-show="cur && !pagesOf(cur, g).length"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M7.500 11V8a4.500 4.500 0 0 1 9 0v3M5.500 11h13v9.500h-13zM12 15v2"/></svg>Staff only. Customers can’t be given these pages.</p>
                            <table class="acl" x-show="cur && pagesOf(cur, g).length">
                                <thead><tr><th>Page</th><th class="c">View</th><th class="c">Add</th><th class="c">Edit</th><th>More</th></tr></thead>
                                <tbody>
                                    <template x-for="p in cur ? shown(g) : []" :key="p.key">
                                        <tr :class="{ nov: !on(p.key + '.view') }">
                                            <th scope="row">
                                                <span class="pi"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="pageIcon(p.key)"/></svg></span>
                                                <span><b x-text="p.title"></b><small x-text="p.hint"></small></span>
                                            </th>
                                            <template x-for="w in ['view', 'add', 'edit']" :key="w">
                                                <td class="c">
                                                    <template x-if="has(cur, p, w)">
                                                        <label class="ck">
                                                            <input type="checkbox" :checked="on(p.key + '.' + w)" :disabled="off(p.key + '.' + w)" @change="toggle(p.key + '.' + w, $event)">
                                                            <span x-text="word(w)"></span>
                                                            <svg class="ic" viewBox="0 0 24 24" aria-label="Locked" x-show="locked(p.key + '.' + w)"><path d="M7.500 11V8a4.500 4.500 0 0 1 9 0v3M5.500 11h13v9.500h-13zM12 15v2"/></svg>
                                                        </label>
                                                    </template>
                                                    <template x-if="!has(cur, p, w)"><span class="na" title="Not used on this page">–</span></template>
                                                </td>
                                            </template>
                                            <td class="mo">
                                                <template x-for="x in extrasOf(cur, p)" :key="x.code">
                                                    <label class="ck pill">
                                                        <input type="checkbox" :checked="on(x.code)" :disabled="off(x.code)" @change="toggle(x.code, $event)">
                                                        <span x-text="x.label"></span>
                                                    </label>
                                                </template>
                                            </td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>
                    </template>

                    <p class="rule"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l7.500 3v5.500c0 4.700-3.200 8.300-7.500 9.700-4.300-1.400-7.500-5-7.500-9.700V6zM9 12l2.200 2.200L15.500 10"/></svg><span><b>Built-in rules.</b> Add or Edit turns View on. Turning View off removes everything else on that page. Whoever endorses a request can never approve the same one.</span></p>
                </section>
            </div>

            <details class="card cmp" x-show="roles" x-cloak>
                <summary><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 7h14M5 12h14M5 17h14"/></svg><span>Compare all roles side by side</span><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9.500l6 6 6-6"/></svg></summary>
                <div class="cmpw">
                    <table class="cmpt">
                        <thead><tr><th>Page</th><template x-for="r in roles ?? []" :key="r.id"><th x-text="r.name"></th></template></tr></thead>
                        <template x-for="g in groups" :key="g.name">
                            <tbody>
                                <tr class="gh"><td :colspan="(roles?.length ?? 0) + 1" x-text="g.name"></td></tr>
                                <template x-for="p in g.pages" :key="p.key">
                                    <tr><td x-text="p.title"></td><template x-for="r in roles" :key="r.id"><td class="sm" x-text="held(r, p)"></td></template></tr>
                                </template>
                            </tbody>
                        </template>
                    </table>
                </div>
            </details>

            <div class="toast" role="status" x-show="msg" x-cloak x-transition.opacity x-text="msg"></div>
        </div>
    </div>
@endsection
