@extends('layouts.app')

@section('title', $title.' · Vouchify')
@section('page', $k)

@push('assets')
    {{-- before shell.js: the "ref" component must exist when Alpine starts --}}
    @vite(['resources/js/reference.js', 'resources/css/reference.css'])
@endpush

@section('content')
    {{-- A reference list. No data here: reference.js fills it from GET /api/{{ $kind }}. --}}
    <div class="band">
        <div class="mod" x-data="ref" data-api="/api/{{ $kind }}">
            <div class="mh">
                <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="{{ $icon }}"/></svg></span>
                <div>
                    <p class="bc"><a href="{{ route('home') }}" x-text="pages[0]?.label ?? 'Home'">Home</a><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg><span>{{ $title }}</span></p>
                    <h1>{{ $title }}</h1>
                    <p>{{ $about }}</p>
                </div>
                <button class="btn" type="button" @click="open()">
                    <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>Add {{ $one }}
                </button>
            </div>

            <div class="card">
                <div class="cap">
                    <div class="find">
                        <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M11 4a7 7 0 1 0 .01 0M16 16l5 5"/></svg>
                        <input type="search" x-model="q" aria-label="Search {{ Str::lower($title) }}" placeholder="Search {{ Str::lower($title) }}" autocomplete="off">
                    </div>
                    <div class="sg" role="group" aria-label="Filter">
                        <template x-for="o in [['', 'All'], ['on', 'In use'], ['off', 'Off']]" :key="o[0]">
                            <button type="button" @click="f = o[0]" :aria-pressed="f === o[0]"><span x-text="o[1]"></span><i x-text="count(o[0])"></i></button>
                        </template>
                    </div>
                </div>
                <table class="mt">
                    <thead>
                        <tr>
                            <th :aria-sort="sorted ? (dir > 0 ? 'ascending' : 'descending') : null">
                                <button type="button" @click="sort()">{{ Str::ucfirst($one) }}<svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 15l6-6 6 6"/></svg></button>
                            </th>
                            <th class="n">In use</th>
                            <th class="n"><span class="sr">Edit</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="i in (items ? 0 : 3)" :key="i"><tr class="sk" aria-hidden="true"><td><i></i></td><td class="n"><i class="s"></i></td><td class="n"></td></tr></template>
                        <template x-for="x in shown" :key="x.id">
                            <tr :class="{ off: !x.is_active, flash: flash === x.id }">
                                <td><div class="who"><button type="button" @click="open(x)" :aria-label="'Edit ' + x.name" x-text="x.name"></button></div></td>
                                <td class="sc n">
                                    <label><input class="sw" type="checkbox" role="switch" :checked="x.is_active" :aria-label="x.name + ' in use'" @change="toggle(x, $event)"></label>
                                </td>
                                <td class="pc n"><span class="pen"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16zM13 7l4 4"/></svg></span></td>
                            </tr>
                        </template>
                        <template x-if="items && !shown.length">
                            <tr class="none">
                                <td colspan="3">
                                    <template x-if="!items.length"><span>No {{ Str::lower($title) }} yet. <button class="link" type="button" @click="open()">Add the first one</button></span></template>
                                    <template x-if="items.length"><span>Nothing matches. <button class="link" type="button" @click="clear()">Clear search and filter</button></span></template>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
                <p class="ft" role="status" x-text="items ? 'Showing ' + shown.length + ' of ' + items.length : 'Loading'"></p>
            </div>

            <dialog class="drawer" x-ref="drawer" aria-labelledby="ref-h" @click="$event.target === $el && $el.close()">
                <form novalidate @submit.prevent="save()" x-show="form">
                    <div class="dh">
                        <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="{{ $icon }}"/></svg></span>
                        <h2 id="ref-h" x-text="(form?.id ? 'Edit ' : 'Add ') + '{{ $one }}'"></h2>
                        <button type="button" @click="$refs.drawer.close()" aria-label="Close"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
                    </div>
                    <div class="fields">
                        <label for="ref-name">Name<input id="ref-name" x-ref="name" x-model="form.name" maxlength="60" autocomplete="off" required></label>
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
