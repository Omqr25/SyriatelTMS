# SEC-065 · Browser support proposal

**Pending sign-off — IT.** The IS Web App requirement at row 7 (workbook sheet row 57) marks browser restriction optional. This proposal defines the support and verification policy for the [SEC-053 access inventory](public-access.md). No browser has been certified by this document.

| Decision owner | Decision | Reviewer | Date | Policy or exception reference | Reviewed revision |
| --- | --- | --- | --- | --- | --- |
| IT / managed endpoints | Pending sign-off | — | — | — | — |

## Proposed support matrix

The proposed minimum is the higher of the numeric floor below and the current stable release. Use the current generally available stable release with current security updates on a vendor-supported OS. Record the actual version at each release. Support follows the stable channel as it advances. IT decides whether to accept any delayed enterprise update ring or Firefox ESR, with an owner, security patch level and expiry for each exception.

| Browser | Proposed minimum | Proposed verification platforms | Required checks | Evidence |
| --- | --- | --- | --- | --- |
| Chrome stable | 145 | Managed Windows desktop and guest Android | Core flows on both, staff workflows on desktop | Pending |
| Edge stable | 145 | Managed Windows desktop | Core and staff workflows, enterprise cookie and PDF policies | Pending |
| Firefox stable | 144 | Supported Windows or macOS desktop | Core and staff workflows, tracking protection and downloads | Pending |
| Safari stable | 26.2 | Supported macOS desktop and guest iOS | Core flows on both, staff workflows on macOS, file picker and native downloads | Pending |

These are proposed application-wide floors, including PDF template editing. They apply to the desktop versions and the listed guest mobile browsers. The bundled PDF.js 6.2.108 uses [Map.getOrInsertComputed](https://developer.mozilla.org/docs/Web/JavaScript/Reference/Global_Objects/Map/getOrInsertComputed). The numbers above reflect its first supported versions in MDN browser-compat-data 8.1.13. The same data lists earlier support for Uint8Array.fromBase64 and Promise.withResolvers. Check the current stable patch and the effective IT policy at rollout. These API data points do not certify complete workflows or establish IT approval.

This proposal makes no compatibility promise for obsolete releases, Internet Explorer, preview channels or embedded app webviews. IT owns managed-browser patching, update channels, device compliance, policy exceptions and enforcement. External guest devices are outside that management boundary. Application access continues to depend on server-side controls. User-Agent strings are spoofable and are unsuitable as authorization evidence. No backend browser filtering is proposed.

## Evidence from the builds

The resolved Vite production targets at `294e1f0` were `es2020, edge88, firefox78, chrome87, safari14` for main and `chrome111, edge111, firefox114, safari16.4, ios16.4` for guest. These targets describe emitted syntax. They cannot establish support for the runtime APIs, OS policies, cloud challenge or PDF worker below. Recheck after bundler or dependency changes by running this command in both `frontend/main` and `frontend/guest` with the release build environment.

```sh
node --input-type=module -e 'import {resolveConfig} from "vite"; const c=await resolveConfig({}, "build", "production"); console.log(c.build.target)'
```

| Capability | Use in the repository | Expected behavior |
| --- | --- | --- |
| HTTPS, ES modules and dynamic imports | Both Vite clients, lazy PDF.js and worker imports in `frontend/main/src/features/certificates/templates/previewAssets.js` | Module scripts and workers load from intended origins with correct MIME types |
| Web Crypto and clock | Both `src/requestHeaders.js` files use `crypto.getRandomValues`. Main certificate issuance and archive actions also use `crypto.randomUUID` | A secure context supplies both APIs. Synchronized clocks keep timestamps within the A4 window |
| Cross-tab storage and visibility | Main `src/context/AuthContext.jsx` uses localStorage, storage events, visibility changes and trusted input | Same-origin tabs synchronize activity and sign-out. BroadcastChannel is optional and unused by this implementation |
| Turnstile and application upload | Guest `src/pages/useTurnstile.js`, `ApplicationFlow.jsx` and `Application.jsx` use a challenge script and frame, AbortController, File and FormData | Permit the configured widget on the approved hostname. Blocked or expired verification must fail closed. See [guest deployment](guest-turnstile.md) |
| PDF rendering and downloads | Main template preview uses PDF.js, module workers, FontFace, canvas and Blob. `CertificateFileActions.jsx` opens a blob URL in an iframe | Verify Arabic and English rendering. Download remains available if embedded viewing is disabled. A native viewer cannot replace the template worker |
| Export and session cookies | Main `src/Api/HrApi/applicantExportsApi.js` submits a native form and follows the scoped redirect | Verify top-level navigation, path-scoped Secure HttpOnly SameSite=Lax cookie, signed download and Range resume on real portal/API origins |
| Optional notifications | Main `public/firebase-messaging-sw.js` and `src/firebase/registration.js` | Test service-worker and notification permission behavior where supported. A denied permission must leave the in-app inbox usable |

## Acceptance record for IT

Use synthetic records and a staging Turnstile widget. Capture the commit, OS, browser version, update policy, managed profile, tester, date and pass/fail evidence for each matrix entry. Keep tokens, links, personal data and cookies out of screenshots and logs.

1. **Core flows.** Load both locales, gallery and application page. Verify challenge success, expiry and retry. Upload supported files and submit once. Check login, recovery and activation with a test account, including rejected link reuse. Exercise both the main client and the backend fallback, checking for a fresh timestamp and nonce on every submission.
2. **Staff workflows.** Use two tabs for the same session. Verify trusted activity extends the idle deadline, background polling alone does not, and logout clears both tabs. Open a PDF, render a template proof, verify font layout and download with the inline viewer disabled.
3. **HR transfer.** Start a large authorized export, resume with Range and renew an expired grant. Confirm a conflicting session cannot redeem the ticket. Repeat under managed cookie and download rules.
4. **Decision.** Attach the real-browser results and effective IT policy. Record approved clients, exceptions, owners and next review date. Rerun affected cases after changes to browser policies, authentication, CAPTCHA, PDF rendering, workers or cross-origin downloads.

Vitest, Node tests and production builds are regression evidence only. A local Chromium 156.0.8078.79 smoke test exercised the fallback page against Laravel with a disposable SQLite database. A valid reset returned 200 and reusing the link with a fresh nonce returned 422. The full device matrix, managed-policy deployment and signed acceptance remain pending.
