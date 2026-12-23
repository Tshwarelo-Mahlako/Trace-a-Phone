<?php
require dirname(__DIR__) . '/app/bootstrap.php';
page_header('Lost phone recovery, made clearer');
?>
<section class="hero">
    <div class="container hero-grid">
        <div>
            <div class="eyebrow">SOUTH AFRICA · LOST PHONE SUPPORT</div>
            <h1>Take the next step<br><em>to find your phone.</em></h1>
            <p class="lead">Report a lost or stolen device, keep your case organised and follow the authorised recovery process—all in one secure place.</p>
            <div class="actions">
                <a class="btn" href="<?= e(url(current_user() ? 'report.php' : 'register.php')) ?>">Report a phone →</a>
                <a class="btn ghost" href="<?= e(url('check.php')) ?>">Check an IMEI</a>
                <?php if (!current_user()): ?>
                    <a class="btn ghost" href="<?= e(url('login.php')) ?>">Sign in</a>
                <?php endif; ?>
            </div>
            <div class="trust">✓ Secure case records　 ✓ IMEI validation　 ✓ Evidence &amp; audit trail</div>
        </div>
        <div class="visual">
            <div class="device">
                <small>PHONETRACE / CASE</small>
                <div class="scan">⌕</div>
                <label>DEVICE REPORT</label>
                <h3>PT-2026-8A31C2F0</h3>
                <div class="bar"><i></i></div>
                <p>✓　Report created</p>
                <p>◉　Verification in review</p>
                <p>○　Network process</p>
                <small class="muted">Illustrative case preview</small>
            </div>
            <span class="float one">✓ IMEI checked</span>
            <span class="float two">↗ Case tracking</span>
        </div>
    </div>
</section>

<section class="section container">
    <div class="center">
        <div class="eyebrow">HOW IT WORKS</div>
        <h2>A clearer path after a phone goes missing.</h2>
        <p class="muted">PhoneTrace helps organise the steps. Network actions remain subject to operator authorisation.</p>
    </div>
    <div class="cards">
        <article>
            <b>01</b>
            <h3>Register your device</h3>
            <p>Enter your IMEI and device details. PhoneTrace checks the format and Luhn check digit.</p>
        </article>
        <article>
            <b>02</b>
            <h3>Submit a report</h3>
            <p>Create a case with incident details and supporting ownership documents for review.</p>
        </article>
        <article>
            <b>03</b>
            <h3>Follow the process</h3>
            <p>Track case updates, mark recoveries, and review authorised network checks from your dashboard.</p>
        </article>
    </div>
</section>

<section class="container notice">
    <b>i</b>
    <div>
        <strong>An IMEI is not a GPS tracker.</strong>
        <p>Entering an IMEI does not reveal live location or subscriber information. Network status checks and blacklist requests require an authorised operator or approved integration.</p>
    </div>
</section>

<section class="cta">
    <div class="container cta-in">
        <div>
            <div class="eyebrow">START YOUR CASE</div>
            <h2>Keep the details in one place.</h2>
            <p>Create a secure account to submit and follow your report.</p>
        </div>
        <a class="btn white" href="<?= e(url(current_user() ? 'report.php' : 'register.php')) ?>">Get started →</a>
    </div>
</section>
<?php page_footer(); ?>
