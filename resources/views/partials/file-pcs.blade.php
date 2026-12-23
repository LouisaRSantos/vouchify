{{-- How many pcs (the filing form): staff see it beside the date, a customer after the issue type (the prototype's step 2) --}}
<div class="s2">
    <label for="f-pcs">How many pcs?</label>
    <div class="qty">
        <button type="button" @click="step(-1)" aria-label="One less">−</button>
        <input id="f-pcs" type="number" inputmode="numeric" min="1" step="1" x-model="f.pcs" required>
        <button type="button" @click="step(1)" aria-label="One more">+</button>
    </div>
</div>
