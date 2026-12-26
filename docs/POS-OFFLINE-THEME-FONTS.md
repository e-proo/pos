# Offline theme fonts (POS Windows field trial)

The first personal Windows lab installation succeeded, including the Visual C++ install/restart. The user then observed slow page loads. Three direct local HTTP requests to login took 0.343–0.347 s; Chrome Network revealed a blocking Bootswatch Google Fonts stylesheet for Lato that timed out after 8.91 s. Local home HTML took 324 ms. This is a client asset dependency, not a confirmed database problem.

## Fix

- Keep the existing seven Bootswatch font families through pinned Fontsource 5.3.1 packages (Lato, Source Sans Pro, Open Sans, Raleway, News Cycle, Roboto, Ubuntu).
- Include only the WOFF2 weights/styles needed by supported themes and their original license files. Preserve the original Unicode ranges and font-display: swap. No changes to print font choices, POS data, or theme CSS declarations outside the font imports.
- Generate the local font faces in both Bootstrap 3 and Bootstrap 5 copied CSS, including RTL variants, during the normal build. Reject new external CSS references or unavailable fonts at build time; verify the actual files on the full build and before Gulp compression. Font files are in public/resources/theme-fonts and are included by the signed native release builder.
- Internet access is required only on a build machine to obtain the pinned npm packages, not on the installed cashier computer.

## Isolated acceptance

- Real npm lock update adds seven exact packages, with no changes to prior dependency versions.
- Full frontend build completed, including Bootstrap security and offline theme verification: 47 CSS files, 1,120 local font references, 168 unique WOFF2 files, 7 font licenses (~2.5 MiB of font assets).
- Chromium loaded all 38 font-bearing Bootstrap theme variants with external requests blocked. All seven font families loaded successfully, zero external attempts, zero HTTP errors; maximum font-ready wait 38 ms in this isolated test. This is not a timing claim for the user's Windows device.
- Native Windows build and field re-test must pass before commercial delivery. The existing installed lab release is signed with its original test publisher: do not edit it manually or replace its trusted key. A new disposable lab build can be installed side-by-side with distinct root and ports.


## Explicitly optional online CAPTCHA

The fresh POS schema defaults Google reCAPTCHA to disabled. It is not an
offline login mechanism: enabling it makes future sign-ins depend on Google.
Office settings now state this directly, including Arabic locales. The server
rejects enabling it with missing or invalid-size keys (500-byte maximum, matching the settings store) before changing settings;
a blank secret field retains an existing secret. Existing enabled CAPTCHA
checks remain mandatory and fail closed, with a 2-second connection limit,
5-second total limit, bounded 16 KiB response, verified TLS, no redirect,
HTTP 200 and an exact JSON boolean success requirement. No automatic CAPTCHA
bypass on outages. This is an availability safeguard, not a change to
password, CSRF, throttling or session security.

Local regression: PHP 8.4.29 validation suite and the general-settings
controller tests against fresh isolated MariaDB 11.8.9. Provider response
semantics are simulated; no Google request or physical device test was made.
