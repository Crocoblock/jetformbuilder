# Form API

Read, validate, plan and apply changes to JetFormBuilder forms through one versioned PHP contract (`jfb-form-api/1`). WordPress abilities (`jet-form-builder/*`) are registered on top of it when the Abilities API exists (WordPress 6.9+). No transport lives here: an MCP server, WP-CLI command or REST controller can be built on the abilities or on the PHP API.

```php
$api = jet_form_builder()->form_api();

$spec = $api->read( 123 );                       // FormSpec (jfb-formspec/2) + version token
$plan = $api->plan( array(
	'form_id'      => 123,
	'base_version' => $spec['version'],
	'operations'   => array(
		array( 'op' => 'update_block', 'id' => 'name:email', 'attrs' => array( 'label' => 'Your email' ) ),
	),
) );                                              // diff, validation, risks; plan_id if appliable
$result = $api->apply( $plan['plan_id'], 'unique-key-123' );
```

Every method checks permissions and returns an array or a `WP_Error` with a stable code (`errors.php`).

## Layout

```text
module.php                 registration, abilities hooks
api.php                    public facade
access.php                 who may use the API (administrators; filter jet-form-builder/form-api/can-use)
errors.php                 error codes
profiles/                  what can be authored: Registry, Block_Profile, Action_Profile, Core_Profiles, Attribute_Rules, Styles
spec/                      Model (working copy), Tree helpers, Reader (FormSpec projection), Version
serialization/             canonical block markup, round-trip check
validation/                whole-form validation: rules, scopes, references, coverage
changes/                   Operations, Blueprint (compiles to operations), Planner
persistence/               Store (plans/operations tables), Lock, History (revisions + meta snapshots), Applier
site/                      Site_Schema: read-only reference of post types, taxonomies, meta keys, title search
review/, assets/           check before publishing: Review (record, checklist in the apply result for the chat), review-panel.js (editor panel, publish lock; off, filter review/editor-ui)
abilities/                 WordPress abilities
```

## Principles

- **Profiles are the single declaration** of what is authorable. Blocks and actions without a profile are read and preserved untouched, never edited.
- **Plan, then apply.** Planning writes nothing to the form. A plan is immutable, owned by its creator, expires after 30 minutes and is bound to the form version and profile fingerprint.
- **Native persistence.** Apply uses `wp_insert_post` / `wp_update_post` / `update_post_meta`, so revisions, caches and `save_post_jet-form-builder` hooks work. Every apply creates a revision with a snapshot of `_jf_*` meta; restore is a normal plan.
- **No stuck forms.** The pre-apply state is stored with the operation. A readback mismatch restores it immediately; an interrupted operation is reconciled by the next status check or apply on the same form.
- **New forms are drafts**; publication stays a human action in WordPress.
- **Published forms are not changed silently.** A plan for a published form has the risk `changes_live_form` and `apply_targets`. `apply( $plan_id, $key, $target )` is refused with `live_form_choice_required` (error data: `targets`, `kind`, `form_id`, `title`) until `$target` is given:
  - `live` writes the form.
  - `draft_copy` creates a draft copy with the change and leaves the form untouched. The copy is marked with `_jfb_form_api_draft_of` and has `draft_copy_of` in `read` and `list_forms`.
- **Promote.** `plan( [ form_id, base_version, promote_draft_id ] )` moves a reviewed copy into the form:
  - Content, `_jf_*` meta and the title are copied over (without the "(draft copy)" suffix). The form keeps its ID and status.
  - A revision of the previous state is kept, and the copy is trashed.
  - `draft_outdated` is returned if the form changed after the copy was made, and `version_conflict` if the copy changed after planning.

## What is authorable (profiles)

| Kind | Types |
|---|---|
| Fields | text (text/email/tel/url), textarea, number, select/radio/checkbox (manual options, default), hidden (current post/user/term, query var, referer, date, manual), date, time, datetime, color picker, range, calculated (formula subset with reference and cycle checks), phone, switcher, wysiwyg, media (risk flags for guest uploads and media creation), repeater |
| Layout | core paragraph/heading (plain text), separator, group, columns/column, conditional block (show/hide; literal conditions, `%field%` comparison values for equal/not_equal, render-state rows referencing existing states, OR groups), form heading, page break, progress bar |
| Actions | save_record, send_email (plain text, `%field%` macros), insert_post (title/content/excerpt map, status), redirect_to_page; conditions on every action |
| Option sources | Choice fields: manual list, or published posts / terms of a viewable post type or taxonomy (value: ID, title or slug; warning above 200 items) |
| Preset | user (current, queried, from the URL), post (current, from the URL), term (current, from the URL + taxonomy) → field map; form record from the URL (fields by name). Map values: properties, `meta:<key>` (user/post/term meta) and `terms:<taxonomy>` (post); private-looking keys refused (`sensitive_meta_key`), unknown keys warned (`unknown_meta_key`). Risks `preset_from_url`, `preset_access_check_off`, `preset_reads_meta`; every preset change returns `preset_explanation` (who sees the values, dangers, manual checks). An existing "Restrict access" opt-out is kept, never set |
| Settings | `_jf_args` (submit type, layout, labels, nonce, …) and `_jf_messages` texts |
| Styles | Crocoblock Styles: all stored values are read; color, range, dimensions, typography, border, choose and select controls can be set per device with strict value grammars (`set_styles`, blueprint `styles`); toggle and text stay read-only |
| Operations | set_title, add/update/move/remove_block, rename_field, add/update/remove_action, set/remove_preset, set/unset_setting, set_styles; blueprint for new forms; restore from a revision |

Core blocks are authorable only while their saved HTML is canonical; a paragraph with formatting or custom classes stays opaque.

## Extending

```php
add_action( 'jet-form-builder/form-api/register-profiles', function ( $registry ) {
	$registry->register_block( 'my-plugin/rating-field', array(
		'has_name'   => true,
		'attributes' => array(
			'name'  => array( 'type' => 'field_name', 'required' => true ),
			'label' => array( 'type' => 'plain_text', 'max' => 200 ),
			'max'   => array( 'type' => 'integer', 'min' => 1, 'max' => 10 ),
		),
	) );
} );
```

Add golden fixtures for a new profile (they are generated from the registry automatically) and make sure the editor E2E passes.

## Tests

```bash
wp eval-file tests/integration/form-api/api-integration.php                 # API, storage, permissions, locks, recovery
wp eval-file tests/integration/form-api/fields-integration.php              # field profiles, formulas
wp eval-file tests/integration/form-api/layout-integration.php              # layout, conditions, canonical core blocks
wp eval-file tests/integration/form-api/actions-integration.php             # actions, action conditions, presets
wp eval-file tests/integration/form-api/rename-integration.php              # reference rewrite
wp eval-file tests/integration/form-api/settings-integration.php            # form settings
wp eval-file tests/integration/form-api/styles-integration.php              # Crocoblock Styles colors, server CSS
wp eval-file tests/integration/form-api/acceptance-integration.php          # beta acceptance: conflicts, secrets, other actors, expiry
wp eval-file tests/integration/form-api/live-edit-integration.php           # published forms: apply target, draft copy, promote
wp eval-file tests/integration/form-api/presets-integration.php             # presets from the URL and records, explanation, native access at render
wp eval-file tests/integration/form-api/site-schema-integration.php         # get-site-schema, meta and term presets resolved at render
wp eval-file tests/integration/form-api/actions-all-integration.php         # every action profile, refusals, secrets, preset suggestion/formats, review
JFB_FORM_API_FIXTURES=/tmp/f.json wp eval-file tests/integration/form-api/export-fixtures.php
npm run test:form-api-golden -- /tmp/f.json                                  # markup vs real Gutenberg
WP="wp --path=…" PW_CHANNEL=chrome node tests/integration/form-api/e2e.mjs    # live editor + frontend submit
```

The E2E creates a temporary published page and form on the target site and removes them; run it on development sites only.

A clean site for the same checks (CI job `form-api-e2e` does this):

```bash
cd tests/integration/form-api/wp-env && npx -y @wordpress/env@11.17.0 start && cd -
E2E_FIXTURE=/var/www/html/wp-content/plugins/jetformbuilder/tests/integration/form-api/e2e-fixture.php \
WP="cd tests/integration/form-api/wp-env && npx -y @wordpress/env@11.17.0 run cli wp" \
node tests/integration/form-api/e2e.mjs
```
