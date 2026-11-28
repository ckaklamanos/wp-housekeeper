# WP Housekeeper

Keeps a WordPress database tidy on a schedule. Version 1 cleans the `usermeta` table, which grows
fast on membership and course sites: WordPress stores a row for every profile setting of every
user, even when the value is just the default, and keeps dead login sessions forever for users
who never come back. On a site with ~100,000 members that can be half of the table.

Every rule says what it removes and why that is safe, can be previewed, and can be switched off.

## Rules

| Rule | Default | Removes |
|---|---|---|
| `user-default-values` | on | For members: profile settings whose value is exactly what WordPress uses when the row is missing. |
| `expired-sessions` | on | `session_tokens` rows in which **every** login session has expired. |
| `rich-editing-members` | off | `rich_editing = "true"` for members. Read the warning below. |
| `yoast-profile-updated` | off | Yoast SEO's `_yoast_wpseo_profile_updated`. Offered only while the Yoast author sitemap is off. |

**Members** are users whose roles are **all** ticked under *Member roles* on Tools → Housekeeper
(default: Subscriber; tick e.g. Student or Customer if your site uses them). A user with any
other role, or no role, is skipped. Keep staff roles (anyone who works in wp-admin) unticked:
some plugins read these settings on admin screens with their own idea of the default, so staff
rows are left alone.

### `user-default-values`

Each key was checked against the WordPress core code that reads it:

| Key | Value removed | When the row is missing, core… |
|---|---|---|
| `syntax_highlighting` | `true` | reads `'false' !== $value`: highlighting on |
| `comment_shortcuts` | `false` | reads `'true' === $value`: shortcuts off |
| `admin_color` | `modern` (WP 7.0+), `fresh` (older) | falls back to the default scheme |
| `use_ssl` | `0` | truthy check: off |
| `locale` | empty | uses the site language |
| `description` | empty | returns an empty string |
| `default_password_nag` | empty | truthy check: no nag |
| `dismissed_wp_pointers` | empty | returns an empty string |

Values are compared byte for byte, so `True` or `0 ` (with a space) are left alone. WordPress
writes these rows again whenever a profile is saved; the daily run removes them again.

### `expired-sessions`

WordPress only prunes a user's expired sessions when that user logs in again. A row is deleted
only when it unserializes to an array and every session in it has expired. Rows with any valid
session stay whole, so nobody is logged out.

### `rich-editing-members` (off by default)

Unlike the defaults above, a missing `rich_editing` row is **not** the same as `true`:
`user_can_richedit()` then turns the visual editor off for that logged-in user, in every
`wp_editor()`. Members normally never see one, but plugins can show them a classic editor on
the front end (forums, course submissions, support tickets). Only switch this on if nothing on
the site does. Also note: if a member is later promoted to a role that writes content, their
visual editor stays off until their profile is saved once (saving it writes `true` back).

### `yoast-profile-updated` (off by default)

Yoast SEO writes the time of every profile save and only reads it for the author sitemap, where
it also sorts by it. The rule is offered only while that sitemap is off (author archives disabled
or authors set to noindex).

## How it runs

- **Nothing happens until you save the settings once.** After activation, scheduled runs and
  "Run now" delete nothing until the settings on Tools → Housekeeper have been saved, so a fresh
  install never cleans up before someone has reviewed the rules and member roles. (An explicit
  `wp housekeeper run` is not held back.)
- **Daily, by WP-Cron.** Each run works for up to 20 seconds in batches; if work remains, it
  schedules a follow-up run a minute later until done. The first run on a big table can take a
  few dozen follow-ups; after that a daily run takes seconds.
- **Safe deletes.** Rows are read in primary-key order and deleted by ID, and only if the value
  is unchanged since it was read. Deletes use plain SQL (MySQL 5.7+, MariaDB), so
  `delete_user_meta` hooks don't fire; each affected user's meta cache is cleared.
- **One run at a time**, enforced by a lock in the options table. The running process refreshes
  it as it goes; a lock not refreshed for 15 minutes (e.g. after a fatal error) is taken over.
- **Database errors stop the run** with the progress kept; the follow-up run retries, up to five
  times, then the next daily run starts afresh. Nothing is deleted on a failed query.
- **Single-site only.** Multisite shares user tables between sites and isn't supported yet; the
  plugin refuses to activate there.

## Tools → Housekeeper

Switch rules on and off, choose the member roles, preview what each rule would remove now
(nothing is deleted), see the last run, or run now. The preview stops after 15 seconds on very
large tables; use WP-CLI for full counts.

## WP-CLI

```
wp housekeeper status
wp housekeeper run --dry-run
wp housekeeper run
wp housekeeper run --rule=expired-sessions
wp housekeeper roles --set=subscriber,student
wp housekeeper enable rich-editing-members
wp housekeeper disable yoast-profile-updated
```

`run` has no time limit and replaces any unfinished scheduled run. `--rule` runs the given rules
even if they are switched off.

## Adding rules for your site

Leftovers of removed plugins can be added with the `wp_housekeeper_rules` filter, for example in
a must-use plugin:

```php
add_filter( 'wp_housekeeper_rules', function ( $rules ) {
	$rule = new WP_Housekeeper\Usermeta_Values_Rule( array(
		'id'          => 'old-plugin-leftovers',
		'label'       => 'Old Plugin leftovers',
		'description' => 'Old Plugin was removed in 2024; nothing reads these keys.',
		'pairs'       => array(
			'old_plugin_seen_notice' => null, // null = any value
			'old_plugin_mode'        => 'basic',
		),
	) );
	$rules[ $rule->id ] = $rule;
	return $rules;
} );
```

Custom rules are off until switched on. Add `'members_only' => true` to limit a rule to members.
The member roles can also be set in code with the `wp_housekeeper_member_roles` filter. Write
your own rule by extending `WP_Housekeeper\Rule`.

## Before the first run

Take a database backup, then preview. Deleted rows can only be restored from a backup.

## Uninstall

Deleting the plugin removes its settings, schedule and run history. Rows it deleted stay deleted.

## Requirements

WordPress 6.0+, PHP 7.4+, single site. The plugin is not on wordpress.org (`Update URI: false`);
update it with `git pull` or by replacing the folder.

## Licence

GPL-2.0-or-later. See [LICENSE](LICENSE).
