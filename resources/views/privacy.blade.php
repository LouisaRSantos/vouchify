@extends('layouts.guest')

@section('title', 'Privacy policy · Vouchify')

@section('content')
    {{-- Public and the same for everyone, 0 queries (docs/design.md, Privacy policy). The sign-in page's look: the egg and the title on
         the orange, the text on the voucher stub (#login and #stub in login.css). When what Vouchify collects, shares or keeps changes,
         change this text and its date in the same slice. Customers read it: never the names BOS or ERP. --}}
    <div id="login" class="policy">
        <header class="lead">
            <a class="home" href="{{ url('/home') }}">
                <svg viewBox="0 0 100 100" aria-hidden="true"><use href="#mark"/></svg>Back to Vouchify
            </a>
            <img src="{{ asset('img/egg-whole.webp') }}" width="526" height="626" alt="">
            <h1>Privacy policy</h1>
            <p>What Vouchify keeps about you, why, and what you can ask us to do.</p>
            <ul class="pills">
                <li>No ads</li>
                <li>No tracking</li>
                <li>Never sold</li>
            </ul>
        </header>

        <main id="stub">
            <section>
                <i class="badge" aria-hidden="true"><svg viewBox="0 0 100 100"><use href="#mark"/></svg></i>
                <h2>Who we are</h2>
                <div>
                    <p>Vouchify is run by <b>Bounty Plus, Inc.</b> It turns approved claims for broken or missing eggs into vouchers.</p>
                </div>
            </section>
            <div class="tear"></div>

            <section>
                <i class="badge" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 8l8-4 8 4v8l-8 4-8-4zM4 8l8 4 8-4M12 12v8"/></svg></i>
                <h2>What we collect</h2>
                <div>
                    <ul>
                        <li><b>From our Shopify store:</b> your name, email, store code and orders (items, amounts and status). We copy these even if you have never signed in here.</li>
                        <li><b>From you:</b> claim details, notes, and photos or PDFs. Photos are saved again before they are sent, which removes their location data. PDFs are sent as they are.</li>
                        <li><b>From our delivery records:</b> delivery numbers, dates, quantities and your customer code.</li>
                        <li><b>When you sign in:</b> the time, your IP address, and failed tries. Passwords are stored scrambled, so we can't read them.</li>
                        <li><b>If you are staff:</b> your name, email, role, and what you do in Vouchify.</li>
                    </ul>
                </div>
            </section>
            <div class="tear"></div>

            <section>
                <i class="badge" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="7.5" cy="15.5" r="4.5"/><path d="M10.7 12.3 21 2M16 7l3 3M18.5 4.5l2 2"/></svg></i>
                <h2>Signing in with Google</h2>
                <div>
                    <p>We use only your email address, to find your account. We don't save the rest of your Google profile.</p>
                </div>
            </section>
            <div class="tear"></div>

            <section>
                <i class="badge" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 12.5l4.5 4.5L19 7.500"/></svg></i>
                <h2>Why we use it</h2>
                <div>
                    <p>To check claims, make and email vouchers, show you your orders, stop the same delivery being claimed twice, and keep accounts secure.</p>
                    <p>We don't sell your data or use it for ads.</p>
                </div>
            </section>
            <div class="tear"></div>

            <section>
                <i class="badge" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M2.500 12S6 5.500 12 5.500 21.500 12 21.500 12 18 18.500 12 18.500 2.500 12 2.500 12zM12 9a3 3 0 1 0 .01 0"/></svg></i>
                <h2>Who sees it</h2>
                <div>
                    <ul>
                        <li><b>Our staff</b> who handle claims or run the system.</li>
                        <li><b>One test account</b> that may open a customer's pages, read only, to check that they work. Each use is logged.</li>
                        <li><b>Our providers:</b> Shopify, Google, and our hosting and email provider. Some may store data outside the Philippines.</li>
                    </ul>
                </div>
            </section>
            <div class="tear"></div>

            <section>
                <i class="badge" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 3.500a8.500 8.500 0 1 0 8.500 8.500 4 4 0 0 1-4.500-4 4 4 0 0 1-4-4.500zM9 10v.01M9.500 15v.01M14.500 14.500v.01"/></svg></i>
                <h2>Cookies</h2>
                <div>
                    <p>Only the ones needed to sign you in and keep your account secure. Your browser also remembers settings such as dark mode and recent searches. We use no tracking or analytics.</p>
                </div>
            </section>
            <div class="tear"></div>

            <section>
                <i class="badge" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="8.500"/><path d="M12 7.500V12l3 2"/></svg></i>
                <h2>How long we keep it</h2>
                <div>
                    <p>As long as we need it for claims, vouchers and business records.</p>
                </div>
            </section>
            <div class="tear"></div>

            <section>
                <i class="badge" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 3l7.500 3v5.500c0 4.500-3 8-7.500 9.500-4.500-1.500-7.500-5-7.500-9.500V6zM9 12l2.200 2.200L15.200 10"/></svg></i>
                <h2>Your rights</h2>
                <div>
                    <p>Under the Data Privacy Act of 2012 you may ask to see, correct, get a copy of, object to the use of, or delete your data.</p>
                    <p>Email the BIU team, the people behind Vouchify:</p>
                    <a class="btn" href="mailto:biu@bounty.com.ph?subject=Vouchify%20privacy">biu@bounty.com.ph</a>
                    <p>You may also complain to the National Privacy Commission.</p>
                </div>
            </section>
            <div class="tear"></div>

            <p class="hint">Updated December 24, 2026. When this policy changes, we post it here with a new date.</p>
        </main>
    </div>
@endsection
