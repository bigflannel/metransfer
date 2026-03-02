# MeTransfer – Security Review (WordPress Security Handbook)

This document reviews the MeTransfer plugin against the [WordPress Common APIs Security](https://developer.wordpress.org/apis/security/) guidelines: **don’t trust any data**, **validate/sanitize input**, **escape on output**, **rely on the WordPress API**, and **prefer validation/rejection over sanitization where appropriate**.

---

## 1. Guiding principles (handbook)

| Principle | Plugin alignment |
|-----------|-------------------|
| Never trust user input | Input is sanitized and/or validated at REST and admin handlers; tokens and codes are validated before use. |
| Escape as late as possible | Dynamic output uses `esc_attr()`, `esc_html()`, `esc_url()`, and `wp_kses_post()` in the appropriate context. |
| Escape everything from untrusted sources | Database/post meta (recipient, sender name/email, title, description, file names) are escaped when output in the CPT meta box and emails. |
| Never assume anything | Capability checks and nonces are used before admin actions; REST form endpoints require a valid wp_rest nonce; token format is validated before lookup. |
| Validation/rejection over sanitization | Email is validated with `is_email()` after `sanitize_email()`; verification code is validated (length, digits); upload token is validated before use. |

---

## 2. Input: sanitization and validation

### 2.1 REST API (`includes/rest-routes.php`)

- **Nonce**: All three form endpoints (`request-code`, `verify-code`, `upload`) use a single `permission_callback` that requires a valid `X-WP-Nonce` header for action `wp_rest`. Form data is not processed without a valid nonce ([Nonces handbook](https://developer.wordpress.org/apis/security/nonces/)). The block sends the nonce via the `X-WP-Nonce` header. **Good.**
- **Email** (`request-code`, `verify-code`, `upload`): `sanitize_email` in `args`; handlers also use `is_email()` before using as recipient or storage. **Good.**
- **Verification code** (`verify-code`): `code` has `sanitize_callback => 'sanitize_text_field'`; handler validates (length 6, `ctype_digit()`). **Good.**
- **Upload params** (sender_name, transfer_title, description, notification_emails): Handlers trim and use as strings; stored and later output with `esc_html()` / `esc_attr()`. Notification emails are parsed via `parse_notification_emails()` which uses `sanitize_email()` and `is_email()` per part. **Good.**

### 2.2 Admin GET actions (`includes/class-transfer-cpt.php`)

- **action**: Sanitized with `sanitize_text_field( wp_unslash( $_GET['action'] ) )` before comparison to expected action string. **Good.**
- **post_id**, **file**: Cast to `(int)`; used only for array index and capability check. **Good.**
- **_wpnonce**: `sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) )` before `wp_verify_nonce()`. **Good.**
- **metransfer_resend** (notice status): `sanitize_text_field( wp_unslash( $_GET['metransfer_resend'] ) )`; value is only compared to known strings and then escaped in messages. **Good.**

### 2.3 Download by token

- Token comes from rewrite rule `([a-f0-9]+)` and `get_query_var()`. `Transfer_Store::get()` validates with `is_valid_token()` (regex `^[a-f0-9]{32}$`) before any lookup. **Good.**

---

## 3. Output: escaping

- **Block render** (`metransfer.php`): `esc_attr()` for block id, rest URL/path, nonce, JSON strings, notification emails; `esc_url()` for rest base; `wp_kses_post()` for block content. **Good.**
- **CPT meta box** (`class-transfer-cpt.php`): All dynamic values (recipient, sender name/email, title, description, token, file names, status, URLs) are output with `esc_html()` or `esc_url()`; confirm dialogs use `esc_attr()`. **Good.**
- **Email HTML** (`class-email-sender.php`): Site name, titles, URLs, CTAs, file names, codes, and other dynamic text use `esc_html()`, `esc_attr()`, or `esc_url()` as appropriate. **Good.**
- **Download handler**: User-facing error messages use `esc_html__()`. **Good.**

---

## 4. Authentication and authorization

- **REST**: All three form endpoints (`request-code`, `verify-code`, `upload`) require a valid `wp_rest` nonce via `permission_callback` (no form data processed without a nonce). Upload additionally requires either `current_user_can( 'manage_options' )` or a valid `upload_token` from verify-code for the action. **Good.**
- **Admin actions** (delete files, download file, delete file, resend notifications): Each handler checks `current_user_can( 'edit_post', $post_id )` and `wp_verify_nonce( ..., 'action_' . $post_id [ . '_' . $file_i ] )` before performing the action. **Good.**
- **Send flow**: Block render and REST upload both use `current_user_can( 'manage_options' )` to show send UI and allow sending to a recipient. **Good.**

---

## 5. File upload and download

- **Upload**: Uses `wp_handle_upload()` (WordPress allowed MIME types) and `is_uploaded_file()` so only real HTTP uploads are accepted; filenames are sanitized and uniquified. **Good.** (See `docs/standards-and-references.md` § 2.3.1.)
- **Download**: Token validated server-side; path resolved and checked with `realpath()` against upload base to avoid path traversal; disallowed extensions (php, phtml, phar, exe, bat, sh, etc.) never served; `Content-Disposition: attachment` and `X-Content-Type-Options: nosniff`. **Good.**

---

## 6. Storage and data flow

- No raw SQL; options and post meta are used via `get_option()`, `update_option()`, `get_post_meta()`, `update_post_meta()`.
- Token is validated (format) before being used in option keys; no user-controlled keys. **Good.**

---

## 7. Summary

| Area | Status |
|------|--------|
| Input sanitization/validation | REST args use sanitize callbacks; admin GET action/post_id/file sanitized or cast; code validated in handler. |
| Output escaping | Consistently applied (`esc_attr`, `esc_html`, `esc_url`, `wp_kses_post`). |
| Nonces | All form data is gated by nonce: REST endpoints require valid `X-WP-Nonce` (wp_rest) via `permission_callback`; admin actions use `_wpnonce` and `wp_verify_nonce()`. See [Nonces handbook](https://developer.wordpress.org/apis/security/nonces/). |
| Capabilities | Admin actions use `current_user_can( 'edit_post', $post_id )`; send flow uses `manage_options`; upload requires either capability or valid upload token. |
| Upload/download security | Aligned with handbook; defense in depth (MIME + extension blocklist + safe headers). |
