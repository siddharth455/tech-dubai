<?php
/*
 * Career Buddy College+ — Student Application Portal
 * Flow modelled on the Scaler School of Technology application journey, trimmed to 7 steps:
 *   1. Student Details  2. Application Fee  3. Profiling Form  4. Video Essay
 *   5. CBCAT (Test)     6. Interview        7. Admission Result
 *
 * Data: MySQL via api/app.php (see lib/). Login/sign-up: WhatsApp OTP (Exotel).
 * Leads go to the ExtraaEdge CRM from the server. Admin panel: admin/.
 */
require_once __DIR__ . '/lib/referral_capture.php'; // influencer ?ref= links (before any output)
$cfg = require __DIR__ . '/config/config.php';
$ver = fn($f) => filemtime(__DIR__ . '/' . $f);
$program = isset($_GET['program']) ? preg_replace('/[^a-z]/', '', strtolower($_GET['program'])) : '';
$atomCheckoutJs = (($cfg['payment_mode'] ?? '') === 'atom' && !empty($cfg['atom']['merch_id']) && !empty($cfg['atom']['aes_req_key']) && !empty($cfg['atom']['aes_res_key']))
  ? (($cfg['atom']['env'] ?? 'prod') === 'uat' ? 'https://pgtest.atomtech.in/staticdata/ots/js/atomcheckout.js' : (string) ($cfg['atom']['checkout_js'] ?? 'https://psa.atomtech.in/staticdata/ots/js/atomcheckout.js'))
  : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Apply · Career Buddy College+ 2027 Cohort</title>
  <meta name="robots" content="noindex" />
  <link rel="icon" type="image/x-icon" href="assets/images/cbc.logo.png">
  <link rel="preconnect" href="https://fonts.googleapis.com"/>
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin/>
  <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=Fraunces:ital,opsz,wght@0,9..144,400;0,9..144,600;1,9..144,500&display=swap" rel="stylesheet" />
  <link rel="stylesheet" href="assets/css/application.css?v=<?= $ver('assets/css/application.css') ?>" />
</head>
<body>

  <!-- ============ Top bar ============ -->
  <header class="ap-top">
    <a href="index.php" class="ap-brand" aria-label="Career Buddy College+ home">
      <img src="assets/images/cbc-logo-mark.png" width="44" height="32" alt="" />
      <span>Career Buddy College<b>+</b></span>
    </a>
    <div class="ap-top-right">
      <span class="ap-intake">Applications open · 2027 Cohort</span>
      <div class="ap-user" id="apUser" hidden>
        <span class="ap-avatar" id="apAvatar"></span>
        <span class="ap-user-name" id="apUserName"></span>
        <button type="button" class="ap-link-btn" id="apLogout">Log out</button>
      </div>
    </div>
  </header>

  <!-- ============ Auth (sign up / log in) ============ -->
  <div class="ap-loading" id="apLoading"><span class="ap-spinner"></span><p>Loading your application…</p></div>

  <main class="ap-auth" id="apAuth" hidden>
    <section class="ap-auth-intro">
      <p class="ap-eyebrow">Admissions 2027</p>
      <h1>Your journey to a <em>global healthcare career</em> starts here.</h1>
      <p class="ap-auth-sub">Create your account and finish your application in 7 simple steps. Save and come back any time.</p>
      <ol class="ap-auth-steps" id="apAuthSteps"></ol>
    </section>

    <section class="ap-auth-card">
      <div class="ap-tabs" role="tablist">
        <button type="button" role="tab" class="ap-tab is-active" data-tab="signup">Sign up</button>
        <button type="button" role="tab" class="ap-tab" data-tab="login">Log in</button>
      </div>

      <!-- Sign up -->
      <form class="ap-form" id="apSignup" novalidate>
        <h2>Create your account</h2>
        <p class="ap-muted">Already started an application? <button type="button" class="ap-link-btn" data-tab="login">Log in</button></p>
        <label class="ap-field"><span>Full name</span>
          <input name="name" type="text" autocomplete="name" placeholder="As per Class 12 marksheet" required /></label>
        <label class="ap-field"><span>Email address</span>
          <input name="email" type="email" autocomplete="email" placeholder="you@example.com" required /></label>
        <label class="ap-field"><span>Mobile number</span>
          <div class="ap-phone"><span>+91</span><input name="phone" type="tel" inputmode="numeric" maxlength="10" autocomplete="tel-national" placeholder="10-digit mobile number" required /></div></label>
        <label class="ap-field"><span>Programme of interest</span>
          <select name="program" required>
            <option value="">Select a programme</option>
            <option value="bsc" <?= $program === 'bsc' ? 'selected' : '' ?>>BSc in Nursing (Global Track)</option>
            <option value="gnm" <?= $program === 'gnm' ? 'selected' : '' ?>>General Nursing &amp; Midwifery — GNM</option>
            <option value="bpt" <?= $program === 'bpt' ? 'selected' : '' ?>>Bachelor in Physiotherapy (Global Track)</option>
          </select></label>
        <div class="ap-grid ap-grid--tight">
          <label class="ap-field"><span>Create a password</span>
            <div class="ap-pw"><input name="password" type="password" autocomplete="new-password" minlength="8" maxlength="72" placeholder="At least 8 characters" required /><button type="button" class="ap-pw-eye" aria-label="Show password">Show</button></div></label>
          <label class="ap-field"><span>Confirm password</span>
            <input name="password2" type="password" autocomplete="new-password" minlength="8" maxlength="72" placeholder="Type it again" required /></label>
        </div>
        <small class="ap-hint">Use letters and numbers. You'll log in with your mobile number and this password.</small>
        <input type="text" name="website" tabindex="-1" autocomplete="off" aria-hidden="true" class="ap-hp" />
        <label class="ap-check"><input type="checkbox" name="consent" required /> <span>I agree to be contacted by Career Buddy College+ about my application via call, SMS, WhatsApp and email.</span></label>
        <p class="ap-error" data-error></p>
        <button type="submit" class="ap-btn ap-btn--primary ap-btn--block">Verify mobile on WhatsApp</button>
      </form>

      <!-- Log in (mobile + password) -->
      <form class="ap-form" id="apLogin" novalidate hidden>
        <h2>Welcome back</h2>
        <p class="ap-muted">Log in with your mobile number and password.</p>
        <label class="ap-field"><span>Mobile number</span>
          <div class="ap-phone"><span>+91</span><input name="phone" type="tel" inputmode="numeric" maxlength="10" autocomplete="username" placeholder="10-digit mobile number" required /></div></label>
        <label class="ap-field"><span>Password</span>
          <div class="ap-pw"><input name="password" type="password" autocomplete="current-password" maxlength="72" required /><button type="button" class="ap-pw-eye" aria-label="Show password">Show</button></div></label>
        <p class="ap-right"><button type="button" class="ap-link-btn" data-forgot>Forgot password?</button></p>
        <p class="ap-error" data-error></p>
        <button type="submit" class="ap-btn ap-btn--primary ap-btn--block">Log in</button>
        <p class="ap-muted ap-center">New here? <button type="button" class="ap-link-btn" data-tab="signup">Create an account</button></p>
      </form>

      <!-- Forgot password: step 1 -->
      <form class="ap-form" id="apForgot" novalidate hidden>
        <button type="button" class="ap-back" data-tab="login">← Back to log in</button>
        <h2>Reset your password</h2>
        <p class="ap-muted">We'll send a 6-digit code to your mobile number on WhatsApp.</p>
        <label class="ap-field"><span>Mobile number</span>
          <div class="ap-phone"><span>+91</span><input name="phone" type="tel" inputmode="numeric" maxlength="10" autocomplete="tel-national" placeholder="10-digit mobile number" required /></div></label>
        <p class="ap-error" data-error></p>
        <button type="submit" class="ap-btn ap-btn--primary ap-btn--block">Send code on WhatsApp</button>
      </form>

      <!-- OTP (sign-up verification, or password reset with a new password) -->
      <form class="ap-form" id="apOtp" novalidate hidden>
        <button type="button" class="ap-back" id="apOtpBack">← Back</button>
        <h2 id="apOtpTitle">Verify your number</h2>
        <p class="ap-muted">Enter the 6-digit code sent to <b id="apOtpPhone"></b> <span id="apOtpVia"></span></p>
        <div class="ap-otp" id="apOtpBoxes">
          <input inputmode="numeric" maxlength="1" aria-label="Digit 1" autocomplete="one-time-code" /><input inputmode="numeric" maxlength="1" aria-label="Digit 2" /><input inputmode="numeric" maxlength="1" aria-label="Digit 3" />
          <input inputmode="numeric" maxlength="1" aria-label="Digit 4" /><input inputmode="numeric" maxlength="1" aria-label="Digit 5" /><input inputmode="numeric" maxlength="1" aria-label="Digit 6" />
        </div>
        <div id="apOtpNewPw" hidden>
          <label class="ap-field"><span>New password</span>
            <div class="ap-pw"><input name="newPassword" type="password" autocomplete="new-password" minlength="8" maxlength="72" placeholder="At least 8 characters, letters and numbers" /><button type="button" class="ap-pw-eye" aria-label="Show password">Show</button></div></label>
          <label class="ap-field"><span>Confirm new password</span>
            <input name="newPassword2" type="password" autocomplete="new-password" minlength="8" maxlength="72" /></label>
        </div>
        <p class="ap-demo" id="apOtpDemo"></p>
        <p class="ap-error" data-error></p>
        <button type="submit" class="ap-btn ap-btn--primary ap-btn--block" id="apOtpSubmit">Verify &amp; create account</button>
        <p class="ap-muted ap-center">Didn't get it? <button type="button" class="ap-link-btn" id="apResend">Resend code</button> <span id="apResendTimer"></span></p>
      </form>
    </section>
  </main>

  <!-- ============ Application dashboard ============ -->
  <main class="ap-app" id="apApp" hidden>
    <aside class="ap-side">
      <div class="ap-side-head">
        <p class="ap-eyebrow">Your application</p>
        <p class="ap-side-prog" id="apSideProgram"></p>
        <div class="ap-progress"><span id="apProgressBar"></span></div>
        <p class="ap-progress-label" id="apProgressLabel"></p>
      </div>
      <ol class="ap-steps" id="apSteps"></ol>
      <div class="ap-help">
        <p><b>Need help?</b></p>
        <p>Talk to our admissions team</p>
        <a href="tel:+917456000100">+91 74560 00100</a>
      </div>
    </aside>

    <section class="ap-main">
      <div class="ap-panel" id="apPanel" tabindex="-1"></div>
    </section>
  </main>

  <div class="ap-toast" id="apToast" role="status" aria-live="polite"></div>

  <?php if ($atomCheckoutJs !== ''): ?>
  <script defer src="<?= htmlspecialchars($atomCheckoutJs, ENT_QUOTES, 'UTF-8') ?>"></script>
  <?php endif; ?>
  <script defer src="assets/js/proctor.js?v=<?= $ver('assets/js/proctor.js') ?>"></script>
  <script defer src="assets/js/application.js?v=<?= $ver('assets/js/application.js') ?>"></script>
</body>
</html>
