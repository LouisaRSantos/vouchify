@extends('layouts.app')

@section('title', 'People and roles · Vouchify')
@section('page', 'team')

@push('assets')
    {{-- before shell.js: the "team" component must exist when Alpine starts --}}
    @vite(['resources/js/team.js', 'resources/css/lists.css', 'resources/css/requests.css', 'resources/css/customers.css'])
@endpush

@section('content')
    {{-- No data here: team.js reads GET /api/team. Markup follows the prototype's team(). --}}
    <div class="band">
        <div class="mod" x-data="team">
            <div class="mh">
                <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 11a3.5 3.5 0 1 0-.01 0M2.5 20c0-4 3-6 6.500-6s6.500 2 6.500 6M16 4.500a3.500 3.500 0 0 1 0 6.500M18 14c2.500.700 3.500 3 3.500 6"/></svg></span>
                <div>
                    <p class="bc"><a href="{{ route('home') }}" x-text="pages[0]?.label ?? 'Home'">Home</a><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg><span>People and roles</span></p>
                    <h1>People and roles</h1>
                    <p>Who can sign in, and what each role can do.</p>
                </div>
                <button class="btn" type="button" @click="open()">
                    <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>Add person
                </button>
            </div>

            <div class="card">
                <div class="cap">
                    <h2>People</h2>
                    <div class="find">
                        <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M11 4a7 7 0 1 0 .01 0M16 16l5 5"/></svg>
                        <input type="search" x-model="q" aria-label="Search name or email" placeholder="Search name or email" autocomplete="off">
                    </div>
                </div>
                <table class="mt tm">
                    <thead><tr><th>Name</th><th class="n">Role</th><th class="n">Active</th><th class="n"><span class="sr">Edit</span></th></tr></thead>
                    <tbody>
                        <template x-for="i in (items ? 0 : 4)" :key="i"><tr class="sk" aria-hidden="true"><td><i></i></td><td class="n"><i class="s"></i></td><td class="n"></td><td class="n"></td></tr></template>
                        <template x-for="p in shown" :key="p.id">
                            <tr :class="{ off: !p.is_active, flash: flash === p.id }">
                                <td>
                                    <div class="who">
                                        <i class="ava" x-text="initials(p.name)"></i>
                                        <button type="button" @click="open(p)" :aria-label="'Edit ' + p.name"><b x-text="p.name"></b><small x-text="p.email"></small><small class="rl" x-text="roleName(p.role_id)"></small></button>
                                    </div>
                                </td>
                                <td class="d n" x-text="roleName(p.role_id)"></td>
                                <td class="sc n">
                                    <label><input class="sw" type="checkbox" role="switch" :checked="p.is_active" :aria-label="p.name + ' can sign in'" @change="toggle(p, $event)"></label>
                                </td>
                                <td class="pc n"><span class="pen"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16zM13 7l4 4"/></svg></span></td>
                            </tr>
                        </template>
                        <template x-if="items && !shown.length">
                            <tr class="none"><td colspan="4"><span x-text="items.length ? 'Nobody matches. Clear the search.' : 'No people yet.'"></span></td></tr>
                        </template>
                    </tbody>
                </table>
                <p class="ft" role="status" x-text="items ? 'Showing ' + shown.length + ' of ' + items.length : 'Loading'"></p>
            </div>

            <div class="card" x-show="matrix">
                <div class="cap"><div><h2>What each role can do</h2><p class="mute">Changes apply right away. Whoever endorses a request can never approve the same one.</p></div>
                    <div class="sg proles" role="group" aria-label="Role">
                    <template x-for="r in matrix?.roles ?? []" :key="r.id"><button type="button" @click="pick = r.id" :aria-pressed="pick === r.id" x-text="r.name.replace('Account ', '')"></button></template>
                </div>
                </div>
                <table class="perm">
                    <thead><tr><th><span class="sr">Permission</span></th><template x-for="r in matrix?.roles ?? []" :key="r.id"><th :class="{ cur: pick === r.id }" x-text="r.name"></th></template></tr></thead>
                    <tbody>
                        <template x-for="(p, i) in matrix?.permissions ?? []" :key="p.code">
                            <tr>
                                <td><span class="pl" x-text="p.name"></span></td>
                                <template x-for="r in matrix.roles" :key="r.id">
                                    <td :class="{ cur: pick === r.id }">
                                        <label><input class="sw" type="checkbox" role="switch" :checked="r.grants.includes(p.code)" :aria-label="r.name + ': ' + p.name" :disabled="p.code === 'users.manage' && r.id === myRole" @change="grant(r, p, $event)"></label>
                                    </td>
                                </template>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>

            <dialog class="drawer" x-ref="drawer" aria-labelledby="team-h" @click="$event.target === $el && $el.close()">
                <form novalidate @submit.prevent="save()">
                    <div class="dh">
                        <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 11a3.5 3.5 0 1 0-.01 0M2.5 20c0-4 3-6 6.500-6s6.500 2 6.500 6"/></svg></span>
                        <h2 id="team-h" x-text="form?.id ? 'Edit person' : 'Add a person'"></h2>
                        <button type="button" @click="$refs.drawer.close()" aria-label="Close"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
                    </div>
                    <div class="fields">
                        <label for="t-name">Full name<input id="t-name" x-ref="name" x-model="form.name" maxlength="120" autocomplete="off" required></label>
                        <label for="t-email">Email<input id="t-email" type="email" x-model="form.email" maxlength="190" autocomplete="off" :disabled="!!form.id" required></label>
                        <label for="t-role">Role
                            <select id="t-role" x-model.number="form.role_id" :disabled="form.self">
                                <template x-for="r in roles" :key="r.id"><option :value="r.id" x-text="r.name" :selected="r.id === form.role_id"></option></template>
                            </select>
                        </label>
                        <label for="t-pw"><span x-text="form.id ? 'New password (leave empty to keep it)' : 'Password'"></span>
                            <input id="t-pw" type="text" x-model="form.password" maxlength="255" autocomplete="off" placeholder="At least 8 characters">
                        </label>
                        <p class="mute" x-show="form.self">You cannot change your own role. Ask another admin.</p>
                        <p class="err" role="alert" x-text="err"></p>
                    </div>
                    <div class="foot">
                        <button class="btn" type="submit" :disabled="busy">Save</button>
                        <button class="btn alt" type="button" @click="$refs.drawer.close()">Cancel</button>
                    </div>
                </form>
            </dialog>

            <div class="toast" role="status" x-show="msg" x-cloak x-transition.opacity x-text="msg"></div>
        </div>
    </div>
@endsection
