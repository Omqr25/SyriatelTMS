# SEC-071 upload validation

## Deployment

Deploy the backend and both frontends together. No migration or backfill is required. Existing files are unchanged. Laravel checks PDFs locally even when Matching is offline.

- Linux containers install the distribution's QPDF package. Rebuild the web image. On other Debian hosts install the supported security-patched `qpdf` package and verify `/usr/bin/qpdf --version`. Linux tests used QPDF 12.2.0.
- On Windows install the official [QPDF release](https://github.com/qpdf/qpdf/releases) with its DLLs. Set an absolute `QPDF_BINARY=C:/tools/qpdf/bin/qpdf.exe` in the Laravel environment. Verify execution under the web identity as well as CLI. Keep PHP's `sys_temp_dir` and upload temp directory private and writable. Symfony captures page counts through temporary pipes on Windows. Set `sys_temp_dir` explicitly in the active php.ini if Laragon resolves it to an unwritable system directory.
- Enable proc_open, Fileinfo, GD with JPEG/PNG/WebP, ZIP and XMLReader. Image and workbook validation reuse the existing PHP CLI launcher. If autodetection fails, set `CERTIFICATE_PHP_CLI=C:/laragon/bin/php/php-8.5/php.exe` to the actual PHP CLI path. Verify CLI extensions, refresh configuration caches and restart PHP. Local HTTP remains supported.
- Keep the Laravel scheduler running. Parsed workbook results use private UUID directories under `storage/app/private/score-validation`. Normal exits remove them immediately. Hourly cleanup removes abandoned directories older than two hours. Keep this location outside public mappings. Existing preview pruning is unchanged.
- Deploy Matching with its existing environment and Python dependencies. Its API process must be able to launch the same Python interpreter with the app package importable. Restart the service after configuration changes. No additional service or Laravel-to-Matching validation call is required.

## Limits

| Input | Environment key | Default pages | Existing file limit |
|---|---|---:|---:|
| CV | PDF_CV_PAGES | 10 | 5 MiB |
| National ID | PDF_ID_PAGES | 2 | 5 MiB |
| Academic qualification | PDF_QUALIFICATION_PAGES | 5 | 5 MiB |
| Personal photo | PDF_PHOTO_PAGES | 1 | 5 MiB |
| Each task evidence | PDF_EVIDENCE_PAGES | 30 | 10 MiB each, up to three |
| Matching CV | CV_MAX_PDF_PAGES (Python) | 10 | 10 MiB |

Use positive integers. Keep both CV limits aligned. UI hints show the approved defaults. Update the hints in both languages when overriding policy. Server validation messages use the effective limits.

- Laravel gives each attachment up to 8 seconds within a shared 20-second validation budget. QPDF checks password requirements, page count and structure without rewriting bytes. Errors are rejected; non-fatal warnings without recovery errors pass. Permission-restricted documents that open without a password can pass. A missing executable blocks PDFs only. QPDF checks syntax and streams, without guaranteeing that content renders correctly.
- Images must decode within 20 million pixels and 10,000 pixels per edge. PHP child memory_limit is 256 MiB. The same memory budget applies to XLSX parsing with a 20-second timeout, existing 5 MiB input, 128 members, 25 MiB expanded size, one sheet, 5,000 data rows and 20 columns. Parsed JSON is bounded at 25 MiB.
- Matching terminates PDF/DOCX conversion after `CV_CONVERSION_TIMEOUT_SECONDS` (30 by default). This covers process startup and conversion. Downstream embedding, extraction and existing HTTP timeouts are separate. Review latency under production load.
- PHP memory_limit cannot constrain QPDF, Python or all native allocations. Infrastructure should enforce and measure process budgets (targets of 256 MiB for QPDF and 512 MiB for conversion) with OS-level controls and sufficient overall capacity for concurrent requests and the Matching model. The application does not enforce those native memory ceilings.

## Acceptance

Under the web identity try valid modern, locked, over-limit and malformed PDFs, a JPEG and PNG, a task evidence download with a misleading filename, and a valid workbook preview. Verify localized errors, retained form values and byte-identical originals. Disable QPDF only in an isolated test environment to verify safe PDF rejection and continued image uploads. Certificate normalization and applicant export processing retain their own existing behavior.
