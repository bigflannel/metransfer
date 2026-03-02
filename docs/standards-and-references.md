# MeTransfer – Standards and References (Context for Future Development)

This document summarizes the standards, requirements, and references the MeTransfer plugin has been built against. Use it as context when extending or refactoring the plugin.

---

## 1. Product and scope

- **Name**: MeTransfer  
- **Purpose**: File transfer via a single WordPress block.  
- **Core behaviour** (from spec):  
  - **Logged-in admin**: Send files; enter recipient email; recipient gets email with download link (no WordPress login to download).  
  - **Non–logged-in / visitor**: Receive only — upload files; site admin is notified; no arbitrary recipient.  
- **Current implementation** adds: Transfer CPT (wp-admin list), visitor email + verification code gate, configurable notification emails per block, on-page message overrides, sender name / transfer title / description.

---

## 2. Standards we follow

### 2.1 WordPress coding standards

- **PHP**: [WordPress PHP Coding Standards](https://developer.wordpress.org/coding-standards/wordpress-coding-standards/).  
- **Plugin structure**: Namespace `MeTransfer`; one main plugin file with headers; classes in `includes/` with `class-*` filenames.  
- **Plugin headers** (main file): Plugin Name, Plugin URI, Description, Version, Author, Author URI, License, License URI, Text Domain, Requires at least, Requires PHP.

### 2.2 Block development

- **Build**: `@wordpress/scripts` (wp-scripts) for build, dev, and asset generation.  
- **Registration**: `register_block_type()` pointing at `build/` directory; `block.json` for metadata (name, title, description, category, supports, attributes, script/style handles).  
- **APIs**: Use WordPress and block-editor APIs (`wp_enqueue_script`, `wp_enqueue_style`, `@wordpress/components`, `@wordpress/block-editor`, `InnerBlocks`, etc.) — no hardcoded script/style URLs in markup.

### 2.3 Security

- **Reference**: [WordPress Common APIs – Security](https://developer.wordpress.org/apis/security/). A point-in-time review against that handbook is in **`docs/security-review.md`**. See also [Escaping](https://developer.wordpress.org/apis/security/escaping/), [Sanitizing](https://developer.wordpress.org/apis/security/sanitizing/), and [Nonces](https://developer.wordpress.org/apis/security/nonces/).
- **Output**: Escape all dynamic output: `esc_attr()`, `esc_html()`, `esc_url()`; use `wp_kses_post()` for limited HTML.  
- **Input**: Validate and sanitize (e.g. `sanitize_email()`, type/sanitize in REST `args`).  
- **Auth**: Nonces where appropriate (e.g. REST `X-WP-Nonce`); capability checks for “send” and admin actions (`current_user_can( 'manage_options' )` in this codebase).  
- **Uploads**: `wp_handle_upload()`; custom upload dir under `wp-content/uploads/metransfer/`; no direct file URLs — serve via plugin endpoint that validates a token.  
- **Download**: Token-based URL; validate token server-side; disallow executable extensions; safe headers when serving files.

#### 2.3.1 File upload and download security (what can and cannot be uploaded)

- **What can be uploaded**  
  Only file types allowed by WordPress’s **allowed MIME types** (`get_allowed_mime_types()`). This list is filterable via `upload_mimes`. By default it includes common document, image, audio, video, and archive types (e.g. PDF, images, Office docs, ZIP). The plugin does not define its own allowlist; it relies on `wp_handle_upload()`, which rejects any type not in that list.

- **What cannot be uploaded**  
  Any type not in the allowed MIME list is rejected by `wp_handle_upload()`. WordPress’s default list does **not** include executable or server-side script types (e.g. `php`, `phtml`, `phar`, `exe`, `bat`, `sh`). If another plugin or theme adds such types via `upload_mimes`, they could be stored; the download layer still blocks serving them (see below).

- **Upload-time checks**  
  - Only real HTTP uploads are accepted: `is_uploaded_file( $file['tmp_name'] )` is used so path injection or local file inclusion is not possible.  
  - Stored filenames are sanitized and given a unique suffix via `sanitize_file_name()` and a random component.  
  - Files are stored under `wp-content/uploads/metransfer/YYYY/MM/`; no direct public URL is exposed—access is only via the token-based download endpoint.

- **Download-time checks (defense in depth)**  
  Even if a dangerous file were stored (e.g. via a custom `upload_mimes`), the plugin **never serves** files whose extension is in the disallowed list. Disallowed extensions: `php`, `phtml`, `php3`, `php4`, `php5`, `phar`, `exe`, `bat`, `sh`. Single-file downloads return 403 for these; multi-file ZIPs omit them. Response headers use `Content-Disposition: attachment` and `X-Content-Type-Options: nosniff` to reduce execution/display risks.

- **Summary**  
  Upload acceptance = WordPress allowed MIME types. Download serving = token validation + extension blocklist + safe headers. No direct file URLs; all access is through the plugin’s download handler.

### 2.4 Internationalization (i18n)

- **Text domain**: `metransfer` everywhere.  
- **Functions**: `__()`, `_x()` (with context where needed) for all user-facing strings in PHP.  
- **Block (JS)**: `__()`, `_x()` from `@wordpress/i18n` with `'metransfer'`; front-end strings supplied via PHP (e.g. `data-strings`) and translated server-side.

---

## 3. File structure (current)

- **`metransfer.php`** – Bootstrap: headers, defines, `require_once` includes, block registration, render callback, activation/deactivation (rewrite flush).  
- **`src/block.json`** – Block metadata; built copy in `build/`.  
- **`src/`** – Block source: `index.js`, `edit.js`, `save.js`, `view.js`, `style-index.css`, `editor.css`.  
- **`build/`** – Output of `wp-scripts build`; do not edit by hand.  
- **`includes/`** – PHP: `class-transfer-store.php`, `class-upload-handler.php`, `class-email-sender.php`, `class-download-handler.php`, `class-anonymous-verify.php`, `class-transfer-cpt.php`, `rest-routes.php`.  
- **`docs/`** – Documentation (e.g. this file).  
- **`readme.txt`** – WordPress.org-style readme; install, usage, FAQ, changelog.

### 3.1 Production / release

- **Build**: Run `npm run build` to compile block source from `src/` into `build/`. The plugin loads assets from `build/` at runtime.
- **Production zip**: Run **`npm run release`** to build and then create a distribution zip. This uses `wp-scripts plugin-zip`, which includes only the paths listed in the `files` field in `package.json`: `metransfer.php`, `readme.txt`, `includes/`, `build/`. Excluded from the zip: `node_modules/`, `src/`, `docs/`, `context/`, dev notes, and other unlisted paths. The resulting zip is suitable for deployment or for WordPress.org (ensure the “Stable tag” in `readme.txt` and the version in `metransfer.php` are in sync before releasing).
---

## 4. Technical requirements (from spec)

| Area | Requirement | How we do it |
|------|-------------|--------------|
| Storage | `wp-content/uploads/metransfer/` (or subfolder by date/ID); no direct file URLs | `Upload_Handler` with custom `upload_dir`; subdir `metransfer/YYYY/MM` |
| Download | No login; secure token; validate server-side | `Download_Handler`: rewrite rule, token in URL, `Transfer_Store::get()` then serve file or ZIP |
| Email | `wp_mail()`; recipient link + admin notification; filterable; From uses site admin email + site title when available | `Email_Sender::send_to_recipient()`, `notify_admin()`, `send_verification_code()`; filters for subject, message, headers |
| Limits | WordPress defaults (upload_max_filesize, etc.) | No custom limits UI; optional display of `wp_max_upload_size()` in editor |
| Send capability | Admin only (e.g. `manage_options`) | `current_user_can( 'manage_options' )` in render and REST upload handler |
| Visitor flow | Receive only; notify admin | Anonymous gate (email + code) then upload; `notification_emails` from block or site admin |

---

## 5. Out of scope (from spec)

- Custom max file size or file type UI (use WordPress defaults).  
- External storage (S3, etc.).  
- Multiple blocks (one block, two behaviours).  
- Requiring recipient to log in to download.

---

## 6. References

- [WordPress Plugin Handbook](https://developer.wordpress.org/plugins/)  
- [Detailed Plugin Guidelines](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/) (WordPress.org directory)  
- [Add your plugin](https://wordpress.org/plugins/developers/add/) (submit to WordPress.org plugin directory)  
- [WordPress Coding Standards (PHP)](https://developer.wordpress.org/coding-standards/wordpress-coding-standards/)  
- [Block Editor Handbook](https://developer.wordpress.org/block-editor/)  
- [Block API (block.json, register_block_type)](https://developer.wordpress.org/block-editor/reference-guides/block-api/)  
- [@wordpress/scripts](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-scripts/)  
- [REST API Handbook](https://developer.wordpress.org/rest-api/)  
- [Security – Common APIs](https://developer.wordpress.org/apis/security/)  
- [Sanitizing Data](https://developer.wordpress.org/apis/security/sanitizing/)  
- [Escaping Data](https://developer.wordpress.org/apis/security/escaping/)  
- [Nonces](https://developer.wordpress.org/apis/security/nonces/)  
- [Internationalization (i18n)](https://developer.wordpress.org/apis/internationalization/)

---

## 7. Code review notes

- **Structure**: Single block, two flows (send vs receive); PHP classes in `includes/` with clear responsibilities (upload, download, email, transfer store, CPT, anonymous verify). REST routes and permission logic are centralized in `rest-routes.php`.
- **Security**: Upload uses `wp_handle_upload()` and `is_uploaded_file()`; download uses token validation, extension blocklist, and safe headers. Auth: admin capability for send, short-lived upload token (after email verification) for anonymous receive. Transfer tokens are cryptographically random; token format is validated before lookup. Nonces: REST form submissions require a valid `wp_rest` nonce (permission_callback); admin actions use `_wpnonce` and `wp_verify_nonce()`.
- **i18n**: User-facing strings use `__()` / `_x()` with text domain `metransfer` in PHP and JS; block attributes can override success/error messages.
- **Edge cases**: Empty file list, missing file field, invalid/expired token, and ZipArchive unavailable are handled with appropriate errors. Transfer expiry (e.g. 7 days) and upload-token expiry (e.g. 10 minutes) limit exposure.

---

## 8. Implementation order (spec suggestion)

1. Plugin shell: headers, namespace, file structure, wp-scripts, block registration from block.json.  
2. Block UI: front-end and editor; “send” vs “receive” by capability.  
3. Upload handling: endpoint; save to uploads/metransfer/; token.  
4. Admin send: email to recipient with download link; download endpoint.  
5. Visitor receive: same upload; email to admin; optional admin download link.  
6. Security pass: nonces, capability checks, escaping, sanitization, no direct file URLs.

---

*Last updated to reflect the plugin as built to date, file upload/download security (what can and cannot be uploaded), code review notes, production/release workflow (npm run release), and the initial prompt + refined spec (metransfer_plugin_spec).*
