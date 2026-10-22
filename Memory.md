# Memory — Semplice Bridge

Hard-won facts. Read before touching Semplice content programmatically.

- **The frontend does NOT read what the editor shows.** Semplice 6 renders project content from the `wp_semplice_revisions` table ('Latest Version' row), NOT from `_semplice_content` postmeta. Writing only postmeta leaves the public page stale with zero errors. ALWAYS write both stores and byte-verify both.
- **WordPress unslashes writes.** `update_post_meta()` strips one level of backslashes, and REST `get_json_params` strips them too. Send JSON/HTML base64-encoded, `base64_decode` server-side, then `wp_slash()` before `update_post_meta()`. Never trust the write call alone — verify with a server-side byte comparison.
- **amazeinteractive.com login:** https://amazeinteractive.com/secure_26-login (wp-login.php is hidden).
- **Homepage hero** is Revolution Slider 'The Cosmic Bang' (live); 'Jungle Spirit' + 'Chromatic Vapor' are hidden.
- **Image rule (owner):** proper dimensions per placement category, SAME ratio and size across all photos in a set.
- Token lives in the WP option `semplice_bridge_token` — never commit it anywhere.
