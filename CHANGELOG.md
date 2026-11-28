# Changelog

## 1.0.2

- Nothing is deleted by scheduled runs or "Run now" until the settings have been saved once.
- Member check reads roles exactly like WordPress core: a role key counts whatever its value, only
  the first capabilities row counts, and a capability granted directly to the user disqualifies.
- Run lock: per-process token, refreshed after every batch, released only by its owner; a busy
  lock no longer drops the follow-up run.
- A database error stops the run (progress kept) instead of marking a rule finished; retried up
  to five times.
- The daily event is scheduled on activation (and repaired from the Tools screen), not on every
  admin request. Saving the form keeps the setting of rules that are currently unavailable.
- Preview budget 15 s. Role names are no longer lowercased on save; non-string filter values are
  ignored.

## 1.0.1

- Member-only rules now go by role: a user qualifies only if all their roles are ticked under
  *Member roles* (Tools → Housekeeper, `wp housekeeper roles`, `wp_housekeeper_member_roles`
  filter). Default: Subscriber. Replaces the user-level + `edit_posts` check, which treated staff
  roles without `level_N` capabilities (e.g. membership-plugin support roles) as subscribers.
- Rule `rich-editing-non-editors` renamed to `rich-editing-members`; rule argument
  `non_editors_only` renamed to `members_only`.

## 1.0.0

- First release: usermeta rules `user-default-values`, `expired-sessions`,
  `rich-editing-non-editors` and `yoast-profile-updated`.
- Daily WP-Cron run in 20-second batches with follow-up runs, run lock, Tools → Housekeeper
  screen (rule switches, preview, run now, last run) and `wp housekeeper` commands.
- `wp_housekeeper_rules` filter for site-specific rules.
