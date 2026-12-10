# AI Instructions --- E-Paper Content Management Platform

> **Status:** Approved project specification.\
> **Purpose:** This document is the authoritative set of product,
> architecture, security, implementation, and acceptance requirements
> for the project. Follow it before making implementation decisions.
> Where the existing project or starter kit already provides a suitable
> implementation, inspect and reuse it rather than creating a parallel
> system.

## 1. Working rules for the coding agent

1.  **Inspect before changing.** Begin by examining the repository
    structure, `composer.json`, `package.json`, Laravel configuration,
    migrations, routes, Livewire components, Blade components, installed
    packages, tests, and existing project conventions.
2.  **Implement the backend independently.** The
    [Auto E-Paper Display repository](https://github.com/sclause2412/auto_epaper_display)
    defines the display-facing requirements in its
    [HTTP interface](https://github.com/sclause2412/auto_epaper_display/blob/main/docs/EPD2-HTTP-INTERFACE.md)
    and [EPD2 specifications](https://github.com/sclause2412/auto_epaper_display/blob/main/docs/EPD2-SPECIFICATION.md).
    Follow those requirements for communication and image transfer. Its
    [backend documentation](https://github.com/sclause2412/auto_epaper_display/blob/main/docs/BACKEND.md)
    also describes requirements for independent backends.
    The backend in that repository is only a display-testing example,
    not a complete or fully specification-compliant implementation.
    Do not adopt its implementation or infer internal architecture from
    it. API-key management, internal caching, and cache/hash calculation
    follow this project's requirements, not the example backend.
3.  **Respect the existing starter kit.** The project uses the Laravel
    13 + Livewire 4 starter kit. Inspect its actual authentication and
    MFA implementation and use it. Do not assume a different version or
    recreate functionality that is already supplied.
4.  **Do not introduce unnecessary dependencies.** Flux Free only; no
    Flux Pro, WorkOS, Vue, React, or another CSS component framework. If
    Flux Free lacks a component, implement a reusable Blade component.
5.  **Do not invent requirements or protocols.** In particular, do not
    add public API endpoints, alter the display protocol, add hidden
    automation, or change security rules without explicit approval.
6.  **Keep implementation modular.** Use a modular Laravel monolith with
    clear application/domain boundaries. Do not split it into
    microservices.
7.  **Prefer framework abstractions.** Use Laravel services, events,
    jobs, notifications, policies, middleware, Eloquent, Query Builder,
    Storage, Cache, Queue, Scheduler, and Mail abstractions.
8.  **No direct SQL.** All database access must use Eloquent or Laravel
    Query Builder. Do not use raw SQL, database-specific SQL, stored
    procedures, or vendor-specific query features.
9.  **Migrations own the schema.** All schema changes must be expressed
    through Laravel migrations.
10. **Protect existing behavior.** Add tests before or alongside
    changes, preserve existing compatibility, and avoid broad refactors
    unrelated to the requested work.
11. **Never expose secrets.** Do not log passwords, tokens, full API
    keys, OAuth credentials, private calendar URLs, or other secrets.
    Mask secrets in diagnostics and admin interfaces.
12. **Keep documentation current.** Update the root `README.md` and
    relevant technical documentation when behavior, configuration,
    setup, or architecture changes. Record project-specific instructions
    in this file, not in `.ai/rules`.
13. **Work incrementally.** Implement coherent vertical slices, run
    focused tests and quality checks, then run the full suite. Do not
    leave placeholder functionality presented as complete.
14. **When a requirement depends on an external provider or package,
    verify the installed version and actual API before implementation.**
    Do not rely on assumed method names or documentation for a different
    version.

## 2. Technology and engineering standards

### Required stack

-   PHP and Laravel 13.
-   Livewire 4.
-   Flux Free only.
-   Laravel Starter Kit as the foundation for authentication and native
    MFA.
-   Laravel Socialite for Google OAuth sign-in and account linking.
-   Tailwind CSS.
-   Pest, unless the repository's existing template explicitly
    standardizes on another test runner.
-   Laravel Queue, Scheduler, Cache, Storage, Notifications, Mail,
    Events, and Jobs.

### Database and persistence

-   Support MySQL and MariaDB through Laravel's database abstraction.
-   Do not impose an arbitrary minimum database version; use supported
    Laravel abstractions.
-   Do not issue direct SQL queries.
-   Use Eloquent models and relationships for domain persistence; use
    Query Builder where appropriate.
-   Use migrations for every schema change.
-   Use transactions for operations that must be atomic, including
    permission changes, last-admin protection, content deletion
    initiation, key rotation transitions, and account migration.
-   Use foreign keys and deletion behavior deliberately. Preserve
    historical actor snapshots where required rather than relying on
    live user foreign keys alone.
-   Store timestamps internally in UTC. Display timestamps using the
    configured system timezone or the relevant user's/content timezone,
    as specified below.

### Code quality

-   Use `declare(strict_types=1)` in project-owned PHP files.
-   Type method parameters, return values, properties, and DTOs wherever
    practical.
-   Follow the repository's existing PHPStan, Rector, and Pint
    configuration. Do not create competing configurations.
-   CI must run tests, coverage checks, PHPStan, Rector in check/dry-run
    mode, Pint in test mode, and other quality checks already defined by
    the project template.
-   Target 100% test coverage for project-owned application code.
    Exclude framework and third-party code from the project's coverage
    target.
-   Test behavior, authorization, error cases, and security
    boundaries---not only happy paths.

### Frontend and accessibility

-   English UI only.
-   Desktop-first, fully responsive, including the editor on small
    screens.
-   Form field grids use one column by default, two at the `sm`
    breakpoint, and four at `lg`, while preserving logical field groups.
-   Support current and previous major versions of Chrome, Edge,
    Firefox, and Safari.
-   Meet WCAG 2.2 AA.
-   Support Light, Dark, and System appearance.
-   Use Lucide icons throughout the UI, including icons supplied by Flux
    component props or rendered internally by Flux components. Import
    Lucide icons with `artisan flux:icon`. If a Heroicon has no Lucide
    icon with the same name, use an equivalent Lucide icon instead.
-   Use the starter kit's navigation and page structure as the
    foundation. Remove irrelevant starter-kit demo links and content. Do
    not create a disconnected second navigation system.
-   Use breadcrumbs, page titles, active navigation states, and
    parent-group highlighting consistently.
-   Hide navigation/actions the user cannot access, but always enforce
    authorization on the server too.
-   Use reusable Blade components for repeated UI patterns.

## 3. Application domain and content model

The application manages multiple independent e-paper contents. A content
is a separately configured layout/data/rendering unit that can be
requested by one or more displays.

Each content must support, at minimum:

-   Stable database ID used in URLs; names are not unique.
-   Name, required, maximum 150 characters.
-   Optional administrative description, maximum 2,000 characters; not
    rendered onto the e-paper.
-   Active/inactive status.
-   Fixed unrotated width and height in integer pixels.
-   Fixed selection of colors from the global palette, configured
    directly on the content. White is always available in addition.
-   Content rotation: 0°, 90°, 180°, or 270°.
-   Live or scheduled rendering mode and schedule interval in minutes
    where applicable.
-   Content language setting.
-   Per-element dithering settings.
-   Data-source configuration.
-   Element/layout configuration.
-   Content-specific uploaded assets.
-   Assigned users.
-   Assigned display API keys.
-   Tags.
-   Finished-render, preview, cache, hash, and error metadata.

### Names and descriptions

-   Content names may be duplicated.
-   Trim leading and trailing whitespace.
-   Reject empty names.
-   Permit Unicode and ordinary punctuation in names.
-   Treat names and descriptions as plain text; never interpret them as
    HTML or executable markup.
-   The optional description is for administration only and must not be
    rendered.

### Dimensions and display compatibility

-   Content width and height must be positive integer pixel values.
-   Maximum logical content dimensions: 4000 × 4000 pixels.
-   Validate resource limits server-side.
-   For compatibility, transform the physical display dimensions into
    the unrotated content orientation. At 90° or 270°, exchange width
    and height. Both dimensions must exactly match the content.
-   Maximum display dimensions: 4000 × 4000 pixels, portrait or
    landscape.
-   Each content color must have a matching requested display color plane,
    matched by normalized protocol name. The content color selection has
    no meaningful order; use the display's requested plane order for output.
    Additional requested display planes are allowed and must remain empty.
    White is implicit and is not a content color plane.
-   Reject incompatible dimensions or missing content colors using the
    protocol-compliant error response. Do not scale, stretch, crop, or add
    margins to adapt the complete content to a display.
-   The content background is always white. White is implicit in the EPD2
    transfer and remains selectable for elements in addition to the
    content's selected colors.
-   Element-level image resizing, fitting and cropping remain supported.
-   No compatibility migration for existing development content is
    required; there is no production installation to preserve.

### Rotation semantics --- important

The configured dimensions define the unrotated editor surface and
finished rendering. Content rotation changes the pixel order and dimensions
of the final EPD2 transfer, not the editor or rendered previews.

Example: - Content dimensions: 480 × 800. - Content rotation: 90°.
- The editor work surface and finished rendering are
480 × 800, with text readable in portrait orientation. - The EPD2
transfer is 800 × 480, for a landscape display that is physically
turned. - At 0°, an 800 × 480 display is not compatible with an exact
480 × 800 content; at 90°, it is compatible.

Rules: - The editor working surface uses the configured content dimensions
and unrotated coordinates. Do not add a toggle that changes the working
coordinate system. - Editor, final and overview previews show the
unrotated content. - Show a
rotation indicator in the content overview only when rotation is not 0°,
e.g. `↻ 90°`. - Rotation must be included in relevant rendering/cache
identity. - Coordinates and element anchors are interpreted consistently
with the editor's unrotated working surface. For 90° the first
transferred pixel is the top-right content pixel, followed by pixels
down the rightmost content column. Document and test the pixel mapping
for all rotations.

### Content status

-   New content defaults to Active.
-   Inactive content remains visible in normal overview with an Inactive
    indicator/filter.
-   Authorized users may edit or reactivate inactive content.
-   Inactive content must not be served by the display API.
-   Scheduled rendering is paused while inactive.
-   Deactivation does not require a reason.
-   Status changes update last-changed/last-editor metadata and are
    audit logged.
-   A content can be both inactive and orphaned.
-   No archive state and no recycle bin.

### Content creation defaults

-   Creation requires name, width, height, and the content colors
    selected from the global palette.
-   New content defaults: Active, Live rendering, rotation 0°, and English
    language. Element dithering defaults are specified in section 12.
-   Additional settings may be configured after creation.
-   The creator is automatically assigned using ordinary assignment
    rules. If the creator lacks Edit, they cannot edit after creation
    unless they separately have another qualifying permission.

### Content duplication

Duplicating content creates a new, independent content: - Copy layout
and element configuration. - Copy content settings and data-source
configuration. - Copy content-specific uploaded image files into the new
content's own asset context. Do not share mutable content-owned assets
across the two contents. - Do not copy assigned users, API-key
assignments, cached data, generated previews, finished renders, hashes, EPD
variants, or other derived outputs. - The new content receives the
normal creation defaults/creator assignment behavior, with copied
settings where the duplication flow explicitly retains them. - Allow the
user to choose new target width and height and one of: 1. Center
without scaling: keep element positions/sizes and center the original
composition. 2. Proportional scaling: preserve aspect ratio and scale
positions, gaps, fonts, and element sizes proportionally; center the
result. 3. Non-proportional scale/stretch: scale X and Y
independently. - The original content must remain unchanged. -
Duplicating does not notify users assigned to the original.

## 4. Tags

Tags are intentionally a small, simple feature. Do not over-engineer
them.

-   Flat tags only; no category hierarchy.
-   Tag names are normalized to lowercase ASCII slugs.
-   Allowed final characters: `a-z`, `0-9`, and `-`.
-   Transliterate German characters sensibly, e.g. `ä → ae`, `ö → oe`,
    `ü → ue`, `ß → ss`; normalize other non-ASCII letters to suitable
    ASCII equivalents where possible.
-   Convert whitespace and punctuation/special characters to hyphens.
-   Collapse repeated hyphens and trim hyphens from both ends.
-   Maximum normalized tag length: 20 characters. Reject overlong tags;
    do not silently truncate.
-   Prevent duplicate tags after normalization.
-   Normalize while the user types and show the normalized form
    immediately.
-   Suggest existing tags during entry. Suggestions should include exact
    matches first and then plausible similar spellings/near-typo
    matches; show up to 10 suggestions, sorted by relevance.
-   Example: typing `hohenstrasse` should be able to suggest an existing
    `hoehenstrasse`.
-   Do not show a warning or block creation merely because a similar tag
    exists. The user may deliberately create a similar tag.
-   Users with Create or Edit may create tags and assign them where
    their content permissions allow.
-   Admin may additionally rename, merge, and delete tags.
-   If a rename normalizes to an existing tag, merge the tags and
    preserve all content assignments.
-   Deleting a tag removes only tag associations, not contents. Show a
    confirmation including the number of affected contents.
-   Unused tags remain until an Admin explicitly deletes them.
-   Tags never grant access to contents and must not leak content
    details.

## 5. Permissions and content assignments

There are five independent, cumulative permissions:

-   `Admin`
-   `Create`
-   `Edit`
-   `Delete`
-   `Setup`

Admin grants effective full access but does not overwrite, select,
disable, or erase the user's other explicit permissions. If Admin is
later removed, the previous permission combination remains.

### Permission behavior

**Admin** - Full application access. - Can access all contents,
including inactive and orphaned contents. - Can manage users,
permissions, global settings, logical colors, API
keys, external source administration, rendering/cache administration,
and audit logs. - Can create, edit, and delete all contents.

**Create** - Can create contents. - Can assign eligible users during
content creation. - Does not grant visibility into existing contents by
itself. - Without Edit, cannot edit the content after creation. - A
Create-only creator may therefore be unable to edit their newly created
content after saving; show a clear explanation/recommendation during
creation.

**Edit** - Can view and edit assigned contents. - Can manage user
assignments on assigned contents, including removing themselves. - Can
assign/remove existing display API keys on accessible contents, but
cannot create, edit metadata for, activate/deactivate, or delete API
keys. - Can change tags on assigned contents. - Cannot create or delete
contents unless separately granted Create/Delete.

**Delete** - Can view and permanently delete assigned contents. - Does
not gain edit rights. - Can delete a content even when other users or
API keys are assigned; confirmation must show counts of affected users
and API keys. - Does not manage assignments.

**Setup** - Can view assigned contents in the dedicated Setup view. -
Can reveal full API key values only after valid MFA elevation. - Cannot
edit or delete contents and cannot change assignments.

### Access rules

-   Content visibility requires at least one of Edit, Delete, or Setup
    plus an assignment.
-   Admin sees all contents without assignment.
-   Create alone grants no view access.
-   A user can only be assigned to a content if active and currently
    holding at least one of Edit, Delete, or Setup, unless Admin.
-   Assignments are independent of global permissions. If a user loses a
    qualifying permission, their assignment remains but access is lost.
-   Disabled users do not count as active assigned users for orphan
    detection. Their assignments remain and access returns if re-enabled
    with a qualifying permission.
-   Content creator is automatically assigned as a normal assignment,
    not a bypass.
-   During creation, a Create user may assign eligible users. After
    creation, only Edit users assigned to that content and Admin may
    manage assignments.
-   Admin can inspect and manage a user's content assignments centrally.
-   Orphan status is computed dynamically: no assigned active user has
    Edit/Delete/Setup/Admin access. Reasons should distinguish no
    assignments, only users lacking required permission, and only
    disabled users.
-   Admin can see orphaned contents and the reason.
-   Do not add a manually editable orphan flag.

### Server-side enforcement

Use Laravel policies/gates and service-level authorization. Hiding
buttons is not authorization. Check permissions for every action, route,
Livewire method, job enqueue operation, and sensitive data read. Avoid
insecure direct object references by validating access to the actual
content ID.

## 6. User management and account lifecycle

Admin-only user management: - List users with name, email, account
status, permissions, assigned-content count, and last login. - User
detail includes assignments and login activity. - Admin may change
permissions, disable/enable users, hard-delete users, and manage
assignments. - Always preserve at least one active Admin; enforce in a
transaction/server-side invariant.

### Disable and delete

-   A disabled user may authenticate through the normal authentication
    flow but must be denied application access and shown a clear
    suspended-access message.
-   Assignments remain on disable; disabled users do not count for
    orphan access.
-   Re-enabling restores prior permissions, assignments, and MFA
    settings.
-   Hard deletion removes the local user and content assignments, and
    removes provider linkage as appropriate.
-   Preserve historical creator/last-editor actor snapshots, names,
    timestamps, and audit history. Display actor status as active (no
    badge), deactivated, or deleted.
-   If the person later registers again, that is a new account without
    the old rights/data unless an approved migration is completed.
-   User self-deletion is allowed after re-authentication and explicit
    confirmation. The user must manually abort any open account
    migration request first; do not silently abort it.
-   Self-deletion removes permissions, assignments, authorizations,
    account connections, and revokes OAuth/Google Calendar access where
    possible. Content elements remain but disconnected sources show an
    error/invalid status.
-   Preserve historical actor data and audit logs.
-   Notify Admins of successful self-deletion by In-App notification
    only, not email.
-   The last active Admin cannot self-delete, be disabled, or lose Admin
    permission until another active Admin exists.

### Account reactivation requests

-   Disabled users may request reactivation.
-   At most one open request per user.
-   Request expires after 7 days; if unanswered, user may request again.
-   If rejected, enforce a 30-day cooldown.
-   Only active Admins may approve/reject.
-   All active Admins receive email and see the request in the Admin
    area.
-   Show previous deactivation reason/time if available.
-   Approval immediately reactivates the account and preserves
    permissions, assignments, and MFA settings.
-   Rejection requires a reason and sends it by email.
-   Expiration sends the user an email.
-   Admin/user communication for this flow is by email; no in-app chat.

## 7. Authentication, Google, passwords, MFA, and elevation

### Authentication foundation

-   Use the installed Laravel 13 Starter Kit's native authentication and
    MFA implementation. Inspect it before changing it.
-   Do not use WorkOS.
-   Use Laravel Socialite for Google sign-in/linking; do not implement
    OAuth manually if Socialite supports the required flow.
-   Admin may globally enable/disable registration. When disabled, block
    new email/password and Google registrations; existing users may
    still sign in through Google.
-   Require email verification for email/password registration. Google
    verified email may satisfy verification.
-   Unverified accounts are automatically deleted after 7 days. Allow
    resend before expiry.
-   Use Laravel's password-reset flow: time-limited, one-time email
    link. Google-only accounts have no password reset/password change
    path.
-   Password minimum 12 characters. Do not require arbitrary
    uppercase/lowercase/symbol mixtures. Check compromised passwords.
    Rate-limit and temporarily lock out suspicious attempts; never
    permanently auto-disable an account for failed attempts.
-   Password change requires old password, new password twice, logs the
    event, sends a security notification, and terminates all other
    sessions while preserving the current session.
-   Password reset terminates all sessions.

### Google account linking

-   Existing users may optionally link a Google account later.
-   Linking must prevent account takeover; do not automatically link
    solely because email addresses match.
-   Once an account is linked and configured as Google-only, it can sign
    in only through Google; password login is unavailable.
-   Removing Google linkage is allowed only after an alternative
    password login method has been configured and confirmed, with
    re-authentication and audit log.
-   When linking Google to an existing account whose Google email
    differs from the platform email, require confirmation to the
    existing/old email.
-   New Google registration uses Google's verified email only if no
    already-linked identity exists.
-   For Google-only accounts, platform email and verified Google email
    must remain consistent. Do not blindly trust or silently synchronize
    a changed Google email. Reconcile safely; otherwise use account
    migration.
-   Google link changes terminate other sessions; current session may
    remain if re-authentication succeeds.

### MFA

-   Normal users may optionally enable/disable MFA.
-   Admins must have MFA enabled. If a user becomes Admin without MFA,
    immediately require MFA setup in the current session and block Admin
    functionality until completed.
-   Removing Admin permission does not disable MFA.
-   MFA must be completed at every login when enabled. No trusted-device
    skip/remember-me bypass.
-   Normal users may disable MFA only after re-authentication and valid
    TOTP or recovery code. Send security email and In-App notification.
-   Admins cannot disable MFA while they remain Admin.
-   Use native Starter Kit recovery codes. One-time use, safely stored,
    never log plaintext.
-   If MFA is enabled, and login successfully completes MFA, do not send
    an unknown-device login email. If MFA is disabled, send a security
    email for a login from an unknown browser/device. Do not rely on
    persistent device trust.

### MFA recovery

If a user loses both their TOTP device and recovery codes: 1. User
authenticates with username/password and requests MFA recovery. 2. Start
a 12-hour waiting period and automatically log the user out. 3. During
the wait, re-authentication with username/password shows remaining wait
time and logs them out again. 4. After 12 hours, re-authentication
allows completion of an identity form. 5. Only after the form is
submitted are Admins notified by email and In-App. 6. Admin reviews
identity and approves/rejects. 7. Approval resets only MFA; account and
permissions remain unchanged. User signs in and configures MFA again. 8.
Rejection leaves existing MFA intact. 9. User cannot manually cancel
while not logged in. 10. If user regains TOTP/recovery and successfully
logs in during/after waiting, automatically cancel recovery, log
reason/time, notify Admins if already notified, and delete identity
documents as required. 11. Collect identity data/documents only after
presenting clear DSGVO information. Delete the uploaded ID copy
permanently after the Admin decision, whether approved or rejected. Log
reviewer and decision, not document content. 12. If last Admin loses
both MFA and recovery, no application backdoor. Use authorized manual
database intervention only. If another Admin exists, that Admin can
review/reset.

### Elevation mode

-   Elevation is a step-up security state lasting 30 minutes.
-   Activate using valid TOTP, not a recovery code.
-   Bound server-side to authenticated user and current session; not
    transferable to another session.
-   Shared across tabs in the same session; synchronize status by
    polling.
-   Ends on logout, session expiration, session switch, or manual
    deactivation.
-   Show active state and countdown in the UI menu.
-   Expiration requires re-elevation.
-   Verify elevation server-side for every protected action; never trust
    browser flags or URL parameters.
-   Elevation allows multiple protected actions during the 30-minute
    period; do not require re-elevation after every action.
-   Each critical action still requires its own explicit confirmation.

Critical actions requiring Elevation plus separate confirmation: -
Disable/delete another user. - Grant/revoke Admin or change another
user's permissions. - Delete/disable/revoke a display API key. - Reset
another user's MFA. - Change global settings. -
Clear all render caches or all external-data caches. - Bulk operations
such as retrying all failed render jobs. - Approve/reject account
migration. - Approve/reject MFA recovery. - Permanently delete contents
is **not** an Elevation-required action; it requires explicit
confirmation only. - Delete saved finished renderings. - Terminate another
user's sessions. - Cancel a critical queued job when safe.

### Queued critical jobs

-   At enqueue time, verify permission, active elevation, and
    confirmation.
-   Store an immutable snapshot of actor identity, action, and
    authorization time.
-   Once accepted, job proceeds independently of later logout, elevation
    expiry, permission loss, disablement, or deletion of initiating
    user.
-   Workers use controlled server-side privileges, not a live browser
    session.
-   Preserve historical actor snapshot and indicate if actor later
    became disabled/deleted.
-   Admin may cancel a critical queued job only when safe for its job
    type, with active Elevation and confirmation. Completed steps are
    not rolled back.

## 8. Sessions, profile, email, and notifications

### Sessions

-   User profile shows active sessions with browser, device/OS, login
    time, and last activity.
-   User may end an individual session or all other sessions, optionally
    keeping current session.
-   Session termination is audit logged.
-   Sliding inactivity timeout: 12 hours since last activity.
-   Password change ends other sessions but preserves current.
-   Password reset ends all sessions.
-   Google link changes end other sessions, current may remain after
    re-auth.
-   Account migration ends all old-account sessions.

### User profile preferences

-   No UI language selector; UI is English only.
-   User can configure UI date format, 12/24-hour time format, number
    format, personal timezone (default `Europe/Vienna`), and week start
    (Sunday/Monday; default Monday).
-   These preferences affect UI only, not e-paper content.
-   Avatar is generated from initials; no user photo uploads.
-   No username; use full name and email.
-   User can export their own personal data as a ZIP containing JSON and
    their own files, excluding internal security data and other people's
    information.

### Email and notification system

-   Use Laravel Mail/Notifications and configurable Laravel mail
    provider.
-   Unified professional English email templates, HTML and plain text.
-   Queue email delivery with retries/backoff and log failures without
    secrets.
-   User can see verification status and resend confirmation.
-   Security-sensitive email actions (registration, verification resend,
    password reset, migration, MFA recovery, etc.) have fixed,
    code-defined rate limits, not Admin-configurable. Apply limits per
    user and per IP.
-   Critical/system/security emails cannot be disabled by users. Other
    non-critical categories may be configured.
-   Important user-related events also create In-App notifications.
-   Bell icon with unread count; mark individual/all as read; delete
    individual/bulk.
-   Notifications remain until user deletes them. Audit log is
    independent and immutable.
-   Poll In-App notifications via HTTP every 60 seconds; immediate
    refresh on page open and tab focus/return. No WebSockets.
-   Multiple tabs synchronize through the database and next poll.
-   Migration consent must occur through a secure email link only, not
    by clicking the In-App notification. New account receives both email
    and In-App notice.
-   Admin migration approval/rejection sends email and In-App
    notification.
-   Self-deletion sends Admins In-App notification only.
-   Content deletion notifies all users assigned at deletion time via
    In-App only, with content name and deletion time. Do not separately
    notify original creator if no longer assigned.
-   Content assignment add/remove sends In-App notification to affected
    user; removal explains access was revoked.
-   Duplication does not notify users assigned to the original.

## 9. Content editing, concurrency, and editor interaction

### Editor structure

-   Config-driven, form-based editor; not a graphical canvas
    manipulation tool.
-   List all existing elements; add/edit/delete via forms.
-   Element order via up/down buttons only.
-   Preview beside or below editor depending on available space.
-   Preview is optional before saving the existing layout.
-   No drag/drop, object selection handles, resize handles, grouping, or
    layer panel.

### Element behavior

-   All elements use fixed pixel width/height and absolute X/Y.
-   Nine anchors: top-left, top-center, top-right, center-left, center,
    center-right, bottom-left, bottom-center, bottom-right.
-   X/Y and rotation are based on chosen anchor.
-   Negative coordinates allowed; clip to content bounds.
-   All elements can rotate freely in degrees around the selected
    anchor.
-   Element size remains fixed under rotation; only its
    presentation/bounding box changes.
-   Element order defines front/back drawing order.
-   Elements can be temporarily hidden/disabled without losing
    configuration.
-   Delete element requires confirmation.
-   No lock feature.

### Text and dynamic content

-   Fixed text element does not support arbitrary dynamic placeholders.
-   Dynamic data belongs in its own element type.
-   Date/time element may mix literal text pieces with dynamic date/time
    pieces in one element, e.g. "Heute ist Freitag".
-   Any placeholder system must use a fixed allow-list; never evaluate
    arbitrary code.
-   If other approved dynamic placeholders are supported in an element
    type, resolve them before rendering and include resolved data
    in cache identity.

### Unsaved changes and concurrency

-   Manual save only; no auto-save.
-   No local browser autosave or server-side draft autosave.
-   On internal navigation away from editor, show a dialog:
    -   Discard changes
    -   Stay
-   Saving changes requires staying in the editor and using Save layout;
    a preview is not required.
-   On tab close/reload, use the browser's unsaved-changes warning where
    supported.
-   No cross-device draft synchronization.
-   Undo/Redo is client-side for the current editor session, multiple
    steps, no artificial low limit; not persisted.
-   Optimistic locking: on save, compare the editor's loaded version
    with the latest saved version. If another user saved first, block
    the save and retain the current user's unsaved form state.
-   Conflict notice identifies who last edited and when, subject to
    visibility permissions.
-   Detect other-user changes through the existing 60-second HTTP
    polling. Never overwrite local inputs automatically.
-   On conflict, offer:
    -   Reload latest saved version (after confirming that own unsaved
        changes will be discarded).
    -   Copy own unsaved changes.
    -   Save as New if the user has Create permission.
-   Save as New creates an independent content using the ordinary
    creation/duplication rules and permissions. In the editor it is
    available only in the dialog shown after a save conflict.

### Preview/save contract

-   The editor offers three explicit actions in the same view: Preview,
    Preview with border, and Display Preview. Do not generate previews
    automatically.
-   Preview and Preview with border show the layout in true color without
    display-palette reduction, respectively without and with element
    borders. Display Preview simulates the finished display image using the
    content's fixed palette and dithering, including QR/barcodes, without
    navigating to another page.
-   All three previews are rendered at the content's final, unrotated
    resolution and may be displayed smaller in the browser. Clicking a
    preview opens it at its original pixel size in a modal dialog.
-   Previews use the editor's current inputs, including unsaved edits;
    they do not publish a saved render or display transfer.
-   If no relevant editor or external-data changes occurred since a
    successful preview of the requested kind, reuse it. True-color,
    bordered, and display previews are not interchangeable.
-   If relevant editor changes occurred, the old preview is stale;
    require a new explicit preview to display the updated layout.
-   External data may use last-good/stale fallback and show a simple
    notice. This is still a successful preview.
-   Save layout does not require a successful or current preview, even
    after rendering errors. Save as New still requires a current
    successful preview.
-   Do not perform extra data-fingerprint revalidation at save time.
-   Preview may show QR/barcode readability warnings.
-   No automatic generation of editor previews.

## 10. Content elements and formatting

Initial element types: - Fixed text. - Date/time. - News. - Weather. -
Calendar. - Image (uploaded or remote). - Decoration: geometric shapes
and lines. - Lucide icons. - QR code. - Barcode (EAN-13, Code 128). -
Charts (bar, line, pie).

### Text formatting

Support: - Font family, size, color. - Bold and italic. - Horizontal and
vertical alignment. - Line/character spacing. - Wrapping and optional
maximum lines. - Text color is selected from the content's assigned
colors or white. - Resolve selected colors using the central logical
color table. Do not allow arbitrary element HEX colors.

### Images and uploads

-   Accept all static image formats supported by the selected
    image-processing driver.

-   Normalize internally to PNG RGB/RGBA. Retain the source image data
    before element-specific color reduction so subsequent element resizing
    and dithering do not use already reduced pixels.
-   When rendering an image element, use binary transparency: a fully
    transparent source pixel is transparent; any pixel with less than
    100% transparency is fully opaque. Do not alpha-blend partial
    transparency into the content.

-   Do not restrict source uploads to PNG.

-   Reject animated GIF/APNG or any animated input; do not silently
    accept only its first frame.

-   Maximum upload size defaults to 10 MB per image; globally
    configurable by Admin.

-   Correct EXIF orientation and remove EXIF metadata.

-   Do not support or convert embedded color profiles. Users must adjust
    uploaded images beforehand if needed; trust the colors supplied by
    external image sources. Remove profile metadata during normalization.

-   Uploaded originals are content-specific assets.

-   External images use the same normalization pipeline.

-   Image element display modes include crop/scale/fit/contain/cover as
    appropriate, while preserving aspect ratio and avoiding unintended
    distortion.

-   Image element rotation changes only the element presentation; do not
    alter source file.

-   Upload resizing uses this exact formula, preserving aspect ratio and
    never upscaling:

    `scale_factor = MIN(1, MAX(content_width / image_width, content_height / image_height))`

    Apply the factor to both source dimensions.

    Examples for an 800 × 600 content:

    -   2000 × 1000 → 1200 × 600
    -   1000 × 1000 → 800 × 800
    -   2000 × 2000 → 800 × 800
    -   2000 × 1500 → 800 × 600
    -   1000 × 2000 → 800 × 1600
    -   500 × 300 → 500 × 300

### Shapes, gradients, shadows, transparency

-   Own raster drawing layer for lines, rectangles, circles, polygons,
    stars, rounded corners/ends, line width, rotation, and antialiasing.
-   Gradients: linear or radial, exactly start and end color (no
    multiple stops), with configurable direction/center.
-   Gradient endpoint colors are selected from the content's colors or
    white; intermediate gradient colors are reduced to that palette.
-   Transparency is binary: pixels are either fully transparent or fully
    opaque. Do not offer intermediate element opacity.
-   Optional per-element shadows: content color or white, X/Y offset,
    blur, and binary transparency.
-   No SVG rendering implementation initially. Do not introduce parallel
    SVG and raster rendering systems.
-   Antialiasing configurable per element with type defaults.
    Pixel-perfect elements may disable it; QR/barcodes remain sharp.
-   Render at exact content resolution; a one-pixel line should remain one
    pixel. Do not globally supersample/downsample.

### QR codes and barcodes

-   Render directly onto the content at its fixed resolution in element
    order, alongside normal elements. Do not require a separate code-free
    base image or a later code-composition pass.
-   Generate sharp modules/bars with integer module sizes. Content
    rotation occurs only when encoding the EPD2 transfer.
-   Maximize code size within its configured element area while
    maintaining readability and aspect ratio.
-   No interpolation and no dithering inside codes.
-   QR codes support a content color or white and an inverted
    mode that swaps the code color with the white background, including
    the quiet zone. Warn users to check contrast and scanner readability.
-   Draw code and background colors from the content palette and white.
-   Preserve the original element front/back ordering relative to normal
    elements.
-   Standard element properties apply: position, anchor, size, arbitrary
    rotation, visibility, and order.

### Charts

-   Support bar, line, and pie charts.
-   Keep chart rendering within the common renderer and the fixed pixel
    geometry/layout model.
-   External chart data uses the chart data cache policy below.

## 11. Rendering architecture, pipeline, caching, and errors

### Rendering library architecture

-   Prefer Intervention Image v4.
-   GD is mandatory standard/fallback driver.
-   Imagick and libvips are optional and must never be required.
-   Automatically select the best available driver per task; Admins do
    not select/configure drivers.
-   Build one library-independent rendering layer for all elements. Do
    not maintain separate SVG and raster rendering implementations.
-   Use Intervention Image for general image processing.
-   Implement a small project-owned raster drawing library for geometry.
-   Implement a project-owned text rendering layer using managed TTF/OTF
    fonts and GD FreeType where appropriate.
-   Do not add mandatory PHP libraries for features that can be
    implemented with existing stack.
-   SVG is excluded from the initial rendering implementation.
-   Optional drivers must conform to the same defined output behavior.
    GD compatibility tests are mandatory; optional drivers may have
    their own compatibility tests when available.

### Foreground priority and display snapshots

-   Interactive platform work, especially saving and editor previews, takes
    precedence over display rendering and other background computations.
-   Never hold content database row locks while resolving external data,
    rasterizing, reducing colors, or encoding transfers. Use short transactions
    only to capture or publish state.
-   Do not require separate webworker pools or server configuration changes
    for display rendering.
-   Keep the display HTTP protocol synchronous: a cache miss does not become
    a queue-only request or introduce a new pending response.
-   A display calculation freezes its effective content settings, resolved
    data and element configuration at calculation start (stand X).
    Subsequent layout or rendering-setting edits do not abort that calculation.
-   Finish and serve X under its own immutable hash. Never overwrite newer
    content metadata, a newer successful render, or a newer variant with X.
    New requests use the newer saved stand, except for the last-good
    fallback after a rendering failure specified below; scheduled
    content retains its normal last-successful-render behavior.
-   Completed response IDs, including late completions for older snapshots,
    remain fetchable until normal inactivity expiry. A new render changes
    the variant identity rather than deleting previously issued transfers.
    Deactivation and deletion still invalidate all variants immediately and
    prohibit publication or delivery of in-flight results.

### Rendering stages

1.  Resolve layout and data against the content's fixed dimensions and
    palette.
2.  Render elements in their front/back order directly at content
    resolution. Reduce and dither applicable elements against the
    content palette as they are placed; draw QR/barcodes sharply without
    dithering. Use binary transparency.
3.  Store/cache the finished unrotated content image, including codes.
4.  On a display request, validate the fixed content dimensions and
    required color names. Map content colors to requested planes as specified
    in section 3; encode the finished pixels in rotated order and the
    requested protocol plane order and format, leaving extra planes empty.
5.  Store/cache/deliver the EPD output.

Do not generate a separate true-color or code-free base image, scale the
complete content, reduce the entire content to a display palette, or
perform a separate final code-composition pass. Element-level image
scaling and cropping remain supported.

Manual rendering by an administrator creates the finished
unrotated content image. Scheduled rendering likewise creates the
finished image. EPD2 transfers are generated only on display requests,
not pre-generated after manual or scheduled rendering.

### Effective-change rule

-   Render only when effective data/output changes.
-   Do not render blindly on every display request or every scheduler
    tick.
-   The shared content hash identifies the finished rendered pixels,
    fixed dimensions and palette, and content rotation. A change to these
    inputs selects new derived output.
-   Library/font version changes do not force rebuild by themselves. If
    the resulting rendered image differs, the new output hash changes
    naturally.
-   Data-source cache, finished-render cache, encoded display variants, and
    final EPD outputs may be separate cache layers.
-   Cache identity must account for relevant layout/configuration,
    resolved data, dimensions, rotation, content palette, element
    settings and dithering, requested color-plane mapping and order,
    output format/version, and other rendering inputs as appropriate.
-   Reuse identical variants across displays when all effective inputs
    match.
-   Use locks and idempotent operations, including queued jobs, to
    prevent duplicate concurrent generation.
-   On a display request, determine freshness under the content's live or
    scheduled rendering mode before using a cached result. In live mode,
    check effective inputs and rerender when they have changed. In
    scheduled mode, use the last successful render until its scheduled
    update is due; if no render exists, render on the request.
-   If a finished rendering is missing or stale under these rules, render
    it and generate the requested EPD2 transfer. If the finished render
    is valid but the requested EPD2 transfer is missing or stale, encode
    the existing render without rerendering it. Do not serve a stale
    transfer as current unless the render-failure fallback below applies;
    already issued immutable transfers remain accessible according to the
    lifecycle below.
-   If content rendering fails on a display request, immediately use the
    last successful finished render when it is compatible with the
    request's dimensions and colors. Before delivery, validate the selected
    finished render against the request using the render's own dimensions,
    rotation and palette. If no compatible finished render is
    available, return HTTP 404.
-   Reuse the fallback render's matching EPD2 transfer or encode it using
    that render's own dimensions, palette and rotation and the requested
    plane order and format.
-   Log and handle the rendering failure and its retries/notifications
    even when fallback succeeds; do not add a separate log entry for
    fallback delivery. Do not mark the failed inputs as
    successfully rendered or replace newer metadata with the fallback;
    later requests and scheduled work must still be able to retry.
-   If only the requested color-plane order differs, reuse the finished
    render and generate or reuse the EPD2 transfer for that order. Do not
    rerender or redither the content.

### Hash behavior --- authoritative

-   Generate one internal shared content hash from the finished content
    pixels, dimensions, palette and rotation. Codes are included in those
    pixels; a code change that changes pixels changes the hash. Use this
    hash for cache identity, not as the API image hash.
-   The API image hash is SHA-256 of the complete EPD2 transfer body,
    including its header, as required by the display protocol. Different
    display variants can therefore have different API image hashes.
-   `response_id` is the same SHA-256 body hash returned as the API image
    hash. Store byte-identical EPD2 bodies once and let content-specific
    display variants reference the shared file.
-   If a new render succeeds and its finished pixels, dimensions, palette
    or rotation differ, use its new shared hash for new
    variants. Retain already issued immutable transfers and in-flight older
    snapshot results until their normal inactivity expiry.
-   If rendering fails, retain the previous successful finished
    rendering and all its derived variants.
-   Implement the internal cache and hash rules independently of the
    example backend while preserving the required display-facing hash.

### Derived cache lifecycle

-   When a successful new render changes the shared content hash, new
    requests select variants by the new hash. Existing immutable variants
    expire normally rather than being deleted on this change. Delete an
    EPD2 file only after no variants reference it.
-   On failed new render, keep last-good finished output and all
    derived variants.
-   On content deactivation, delete derived display variants and EPD
    files. Retain originals, necessary config/data, and last successful
    content overview preview. Retain other files only if necessary to
    rerender.
-   Reactivation does not mass-prebuild; finished render and display
    variants are created on demand.
-   Last successful overview preview remains while inactive.
-   Display variants/EPD files expire after 10 days without access.
-   Same variant may be reused across multiple displays.
-   A display request generates a missing variant directly rather than
    requiring a queued job for the normal case.
-   If concurrent requests need the same missing variant, only one
    request generates it; the others wait and reuse that result. Variant
    identity includes all effective inputs, not just display dimensions.
-   Waiting requests wait up to 30 seconds; on timeout send a
    protocol-compliant temporary error, allowing the display to retry.
    A waiting request timing out must not cancel the generation.
-   Variant failures use central queue/retry system. After retries
    exhausted, log and notify under global error rules; keep the finished
    rendering.
-   Queued display-triggered work, including retries, receives High
    queue priority.
-   Add no server-side retry/cooldown; displays themselves wait one hour
    after five failed attempts.

### Manual rendering and preview

-   Manual render is an administrator operation, available alongside cache
    and other administration operations rather than on normal content pages.
    It creates the finished content rendering.
-   The three editor previews follow the preview/save contract in section 9.
    Display Preview uses the same content rendering behavior as display output,
    with frozen resolved inputs. Do not offer separate pipeline-stage
    previews.
-   Saving a layout generates an independent overview preview using normal
    unrotated display rendering, including QR/barcodes. Scale the result
    proportionally to at most 100 × 100 pixels; interpolated colors are allowed.
    Store only the reduced image for the overview, never for display output.
-   The overview preview changes only when the layout is saved. An unsuccessful
    preview generation retains the previous overview preview.
-   Tiles use contain/fit without distortion, same tile dimensions, and
    neutral background/placeholder if no preview exists.

### Output size and failure

-   Maximum finished-render file size: 50 MB.
-   Maximum final EPD output file size: 50 MB.
-   If exceeded, abort in a controlled manner; do not silently crop,
    reduce quality, or change settings.
-   Retain last successful output.
-   Log size, content, stage, and technical cause.
-   Notify Admins and Edit users for affected contents according to
    existing error-notification rules.

### Element-level failures

-   A failed element should be logged; continue rendering the rest where
    safe.
-   The editor layout preview shows a visible error marker at the element
    position and an understandable message. The display-rendering view
    shows the actual rendering without image placeholders or image error
    messages; a missing image is simply absent.
-   A hard rendering error that prevents successful preview blocks Save
    as New, but not Save layout.
-   Warning-only fallback (e.g. stale external data) may still count as
    successful preview.
-   Edit users see understandable messages; Admins can inspect technical
    details, stacktrace, renderer, job information, and logs.
-   Mask secrets.

### Golden-master rendering tests

-   Fixed reference images for major element types and rendering stages.
-   Include line widths/end caps, shapes/rotation, fonts, transparency,
    gradients, shadows, palette reduction, dithering, QR, and barcode.
-   Pixel-perfect final RGB comparisons; no tolerance.
-   Reference changes require conscious review.
-   GD tests are mandatory.
-   Do not use a tolerance that hides regressions.

## 12. Content colors and logical colors

### Content palette

-   Assign a selection of non-white logical colors from the
    global table to each content. White is always available separately
    and is the fixed content background. The selection has at least one
    distinct color and fits the EPD2 limit of 255 color planes.
-   Element color selectors offer only the content's assigned colors and
    white. Do not offer arbitrary HEX colors or other global colors that
    have not been assigned to the content.
-   Resolve selected colors through the global table. Changes to a global
    color definition must be reflected in subsequent render/cache
    identities and output.
-   Preserve logical color identity through rendering and encoding even
    if two global colors have identical reference HEX values.

### Logical color table

-   Admin-only.
-   Each logical color has protocol code/name and reference HEX.
-   Protocol code/name must match the protocol string exactly.
-   Admins can add logical colors manually with a protocol name and reference
    HEX.
-   Admins can delete logical colors only if no content uses them. White
    cannot be deleted or renamed to another logical color. Colors cannot be
    deactivated.
-   The logical-color deletion view lists contents to which the color is
    assigned and links to their settings. A color cannot be removed from a
    content while its elements reference it.
-   Renaming code/name requires a warning; no aliases.
-   Reference HEX values may be changed at any time, except that white
    remains `#FFFFFF` as required for the fixed white background.
-   Normalize incoming code/name by trimming and lowercase matching as
    already specified for protocol behavior; do not alter the protocol
    string itself.
-   Unknown extra display color names do not by themselves make an otherwise
    compatible request unsuitable; their planes remain empty. A missing
    content color makes the request incompatible.
-   Log unknown color with non-secret API key identity, content,
    timestamp, and value; deduplicate repeated log events within a
    reasonable window. Never log the full key.
-   Admin dashboard includes an Unknown Display Colors view with value,
    keys, contents, first/last occurrence, and count.
-   Admin can add an unknown color to the logical table with HEX. No
    ignore/mark-resolved action; once added, future updates work.

### Palette conversion and dithering

-   User-configured element colors must be content colors or white;
    logical colors use the exact central reference HEX.
-   Reduce source image colors and generated intermediate colors, such as
    gradient shades, against the content palette and white using CIELAB
    and Delta E 2000 for perceptual nearest-color selection.
-   Do not distribute Delta E directly as a vector in error diffusion;
    use an appropriate linear color-space method for error diffusion.
-   Ordered dithering uses a 4 × 4 Bayer threshold matrix.
-   Configure dithering per element. Offer Off, Blue Noise,
    Floyd–Steinberg, 4 × 4 Bayer, Atkinson, Jarvis, and Stucki.
    Blue Noise is the default wherever dithering is enabled by default.
    Do not use the former content-wide dithering setting.
-   Text, date/time, and icons default to Off. When their configured
    color exists in the display palette, preserve that color even when
    dithering is enabled; antialiased edges must not introduce other
    foreground colors.
-   Shape outlines never dither and use the nearest display color.
    Shape fills, including gradients, and images default to Blue Noise;
    their dithering method is configurable per element.
-   Images default to reducing against all content colors and white. An
    image may instead select one content color or white as foreground and
    reduce against that color and white.
-   Apply these defaults to existing elements without a per-element
    setting as well as newly created elements.
-   Test experimentally against e-paper reference images.
-   Use binary transparency and draw elements in their configured order.
-   QR/barcodes are sharp and not dithered.

## 13. Display API, key lifecycle, statistics, and security

### Protocol compatibility

-   The [Auto E-Paper Display HTTP interface](https://github.com/sclause2412/auto_epaper_display/blob/main/docs/EPD2-HTTP-INTERFACE.md)
    and [EPD2 specifications](https://github.com/sclause2412/auto_epaper_display/blob/main/docs/EPD2-SPECIFICATION.md)
    define the display-facing request/response, authentication transfer,
    image format, hash, status codes, and error responses. Follow the
    applicable requirements for independent backends in the
    [backend documentation](https://github.com/sclause2412/auto_epaper_display/blob/main/docs/BACKEND.md).
-   Implement API-key management, content management, and internal
    cache/hash calculation independently according to this project's
    requirements. Do not copy the example backend's implementation or
    treat its internal behavior or example content IDs as requirements.
-   Exception: the 64-character `response_id` also identifies the
    rendered image version. It must not identify different EPD2 bodies
    after content changes. Invalidated response IDs may return the
    protocol's unknown-response error; they must never deliver a
    different version.
-   Do not add or change public API behavior without explicit approval.
-   API key transfer uses the mechanism defined by the HTTP interface;
    internal key management follows this project's requirements.
-   Invalid content ID/key responses follow the HTTP interface.
-   Invalid, inactive, and deleted keys return the same outward
    authentication error as required by the HTTP interface; log the actual
    internal cause.
-   Add integration tests for display-facing behavior against the
    protocol requirements, not the example backend's implementation.
-   HTTP/HTTPS, redirects, secure cookies, URL generation, and trusted
    proxies follow Laravel/server configuration. The operator controls
    server HTTP-to-HTTPS configuration.
-   Trust forwarded headers only from configured trusted proxies.

### API key model and permissions

-   API keys have a name and description.
-   Users who can access a content may see the name/description of its
    assigned keys.
-   Only Admin can create keys, edit key metadata, delete/revoke, and
    activate/deactivate.
-   As an explicitly approved operational exception, a server operator
    may create and assign a test key using the one-time Artisan
    provisioning command. Server access authorizes this command; the
    generated key is displayed once and must never be logged. This does
    not change the authorization requirements for the web interface.
-   Admin and Setup can reveal full key values only after valid
    Elevation, and only for keys assigned to contents they can access
    (Admin can access all).
-   Edit cannot reveal full keys.
-   Keys are masked by default.
-   In Setup view, support per-key Show/Hide and Show all/Hide all for
    the currently filtered/accessibile content list.
-   On elevation expiry, remask.
-   Print view reflects current visibility: only currently revealed keys
    print in full; masked keys remain masked.
-   Generate keys securely and encrypt at rest so authorized users can
    reveal later. A secure hash may also be stored for efficient
    authentication. Never log full keys.
-   Keys can be assigned to multiple contents; a content may have
    multiple keys.
-   Edit users may assign/remove existing keys to/from accessible
    contents; they cannot create or change key metadata or status.
-   Setup cannot assign keys.
-   Inactive keys remain stored/assigned but cannot authenticate; Admin
    may reactivate.
-   Deleting/revoking a key requires confirmation showing all affected
    contents and warning that displays will no longer authenticate.
    Remove its assignments; do not delete contents.
-   Admin key detail shows associated contents and each content's last
    successful access through that key.
-   Admin sees last successful use timestamp.
-   Dashboard warning only (no email) for keys unused for more than 90
    days.

### Key rotation

-   Admin may replace a key; new key inherits all content assignments.
-   Old key remains active alongside new key for a fixed 30-day
    transition.
-   Admin may revoke old key early.
-   After 30 days, old key must be invalid server-side even if scheduler
    is delayed; scheduler handles actual revocation/cleanup after
    downtime.
-   Only one active rotation per old key; cannot begin another until
    previous rotation completes or old key is revoked.
-   UI shows both keys' rotation state and remaining time. Full values
    only after MFA elevation.
-   Rotation/revocation is audit logged.

### API security and rate limits

-   Rate-limit invalid authentication attempts with fixed hardcoded
    security thresholds; not Admin-configurable.
-   Combine IP and key limits; unknown/invalid key requests are
    IP-limited.
-   Limit invalid attempts to 20 per IP and 10 per known key per minute.
    Preserve the protocol's `403` authentication response after a limit
    is reached; valid credentials must remain usable.
-   Log suspicious bursts.
-   Do not throttle successful requests due to invalid-attempt limits.
-   Do not add an extra server retry/cooldown policy beyond the defined
    behavior.

### Display request statistics

Successful API requests are not individually audit logged; maintain
aggregate statistics: - Successful fetch count per display/API key. -
Failed fetch count. - Timestamp of last successful fetch. - Timestamp of
last error. - Frequency of requested content resolutions. -
Display-variant generation duration.

Rules: - Keep statistics for one year. - Daily aggregates. - Preserve
exact last-success and last-error timestamps. - For durations, retain
count, average, and maximum. - Aggregate timezone is the configured
system timezone. - Base system timezone configured by `APP_TIMEZONE`,
default `Europe/Vienna`. - Store internally in UTC; display system-wide
logs, queue events, errors, and admin stats in system timezone. User and
content timezone remain independent.

## 14. External data sources in detail

### Global external source administration

-   Admin-only global settings page.
-   Configure cache durations, request limits, timeouts, and maximum
    file sizes centrally.
-   No per-source override settings.
-   Defaults:
    -   Weather: 60 minutes.
    -   RSS/Atom: 15 minutes.
    -   Calendars: 30 minutes.
    -   External images: 60 minutes.
    -   Charts: 30 minutes.
-   Global external-data status overview shows reachability
    (reachable/limited/unreachable), last success/error, consecutive
    errors, contents using the source, and last error.
-   Admin may clear the entire external-data cache globally. Do not add
    individual domain/source cache clear or manual refresh buttons.
-   Clearing removes external cache entries/files, including cached
    external image originals, but not uploads, configuration, or
    permanent assets. Data is fetched lazily next time used; do not
    mass-refresh.

### Weather

-   Open-Meteo first; keep provider architecture modular.
-   Refresh only when a content render needs weather data and the
    shared cache is stale/missing; no periodic weather scheduler.
-   Normalize/reuse location cache by coordinates.
-   Per location at most one request/hour.
-   Store coordinates to at most two decimal places.
-   Provide a small map picker and reusable named places.
-   Use locks to avoid duplicate fetches.
-   On error use last successful data or blank values; do not block
    rendering. Log and notify persistent outage under global rules.
-   Optional last-updated timestamp.
-   Normal weather element can combine multiple values/icons. Automatic
    day/night icon based on sunrise/sunset.
-   Missing individual values show `-`; if all values are missing, all
    show `-`.
-   Language follows content language or element override where allowed.
-   Number formatting follows selected content language; no per-value
    decimal-place setting.
-   Per-value/icon styling; allow style copy.
-   Layout engine supports columns, spans, percentage widths summing to
    100, limited nesting, automatic row heights, pixel spacing.
-   Overflow produces warning, clipping, and logging; do not substitute
    `-` for overflow.
-   Preview fake modes: live, short fake, long fake. Fake data is never
    persisted or used in actual rendering.
-   Seven-day forecast is a separate element; 1--7 days; full-day blocks
    only; selectable fields, order, and individual styling.
-   Supported weather fields: temperature, humidity, feels-like,
    precipitation, pressure, cloud cover, visibility, wind
    speed/direction, current status/day-night icon, UV, min/max
    temperature, sunrise/sunset, moon phase, precipitation
    probability/type.
-   For multiple heights use near-ground values.
-   Units per weather element: temperature C/F; wind km/h, mph, m/s,
    knots; precipitation mm/inches.
-   Global unit defaults apply to new elements only; existing elements
    do not silently change.
-   Language choices: German, English, or Individual. Individual allows
    each element to choose German/English. If content language is German
    or English, hide the per-element selector. UI language remains
    English only. Default content language is English.
-   Date/time timezone defaults to system `Europe/Vienna`, but may be
    overridden per element using IANA timezone; honor DST.

### RSS/Atom news

-   Initially support RSS/Atom only; no external news APIs. ORF feeds
    are the first target via `rss.orf.at`.
-   Admin centrally manages feeds: name, URL, active status, last
    success, status, errors.
-   Editor selects active feeds.
-   A news element can combine multiple feeds; configure feed order, max
    articles, date sort, and deduplication.
-   Article fields: title, summary, publication date/time, source name,
    original link. Configure which fields display.
-   Shared feed cache 15 minutes; refresh only when rendering needs
    stale/missing data. Use locks and last-good fallback.
-   Time window configurable (e.g. last 24 hours/7 days).
-   Auto-fit number of articles based on available space; display each
    article fully or omit it, never clip an article.
-   Newest first.
-   Optional empty state.
-   Deduplicate by canonical URL, fallback title + source + timestamp.
    Keep the version from the first configured feed.
-   If a feed fails, use last successful data; if none exists, ignore
    that feed while others continue.
-   Sanitize HTML: preserve basic bold/italic, remove scripts, ads,
    foreign HTML, unsafe embeds. Do not render images.

### Calendars

-   Support official Google Calendar API and iCalendar `.ics` URLs from
    the beginning.
-   Shared cache 30 minutes.
-   Fetch maximum 65 days into future and 35 days into past; include
    current and next month where relevant.
-   Refresh only when rendering needs stale/missing data; shared per
    connection, with locks and last-good fallback. Do not block
    rendering on source failure.
-   Calendar connections are user-owned, not centrally owned by Admin.
-   A platform user may connect one Google account for calendar
    integration and store unlimited named ICS URLs.
-   User selects their own calendars.
-   User may share a connection with named individual platform users
    only; no groups.
-   Only owner grants/revokes shares.
-   Admin does not automatically gain access to private credentials,
    OAuth tokens, or private ICS URLs.
-   A recipient sees only the calendar name and data needed to use it,
    not connection credentials/details.
-   Shared users may use the calendar in contents they are otherwise
    authorized to access.
-   Owner has a usage overview even if they cannot access the content;
    show only content name, element name, assigned users, and usage
    status.
-   Owner may disconnect/remove a connection anytime. Warn that affected
    elements remain but no new data is fetched.
-   Cached last-good data may remain until normal cache expiry; show
    source error/disconnected status.
-   User may remove their own calendar link from individual elements
    through usage overview even without content access.
-   Google integration: one connected Google account per platform user.
    Other calendars may be shared to that Google account, or another
    platform user may connect their account and share through the app.
-   A shared recipient can use the calendar but cannot edit owner
    credentials.
-   If owner disconnects, elements remain, source becomes invalid, last
    cache remains until expiry, and error is shown.
-   If owner hard-deletes their platform account, delete Google
    credentials and revoke app shares where possible; preserve
    elements/content but source becomes disconnected. Cached data
    expires normally.
-   On account migration, preserve calendar connection records and
    assignments; mark Google connections as requiring reauthorization
    under the new account.
-   ICS URLs are unlimited, named, shareable, and removable.
-   Calendar timezone options: original event timezone, content default,
    or custom IANA timezone; honor DST.
-   Expand recurrence correctly and handle exceptions/cancelled events.
-   Normalize free/busy to `free`/`busy` only when explicitly available
    from source; do not infer. Missing/ambiguous means blank.
-   All-day events show an all-day icon instead of time.
-   All-day/multi-day events remain while ongoing (end \> now), do not
    duplicate each day, show title + all-day icon, and no date range.
    Past-started ongoing events remain.
-   Calendar colors use the content's assigned colors or white. Map
    external source colors and calendar defaults to the content palette;
    per-element/content overrides take precedence and must be selected
    from the content's colors or white.
-   Calendar element may combine multiple calendars.
-   Choose event fields per element.
-   Auto-fit event count within chosen horizon (today, today + tomorrow,
    next 7/30 days); show whole events or omit, never clip.
-   Past-event option: Yes means only today's past events remain
    visible; No hides an event once it is past. Ongoing events remain.
-   Sort start time ascending; all-day events first; stable ordering for
    equal times.
-   Optional empty-state text.
-   Monthly calendar view is a separate element; mark days with events,
    support multiple calendars/colors, and may be placed beside an event
    list.
-   If owner revokes sharing, existing linked elements continue
    fetching/rendering; recipient loses edit access to the connection
    but may move, hide, delete, or unlink their element. Owner can
    remove a calendar from an element via usage overview even without
    content access.

### External images

-   Uploads and direct public image URLs only.
-   Public direct Google Drive/Dropbox/OneDrive links are acceptable
    only if they return image bytes without login; no provider APIs.
-   No private authentication for external image URLs.
-   Detect HTML preview pages and show guidance to obtain a direct image
    URL.
-   Global cache 60 minutes; fetch lazily during rendering.
-   Use last-good image on failure.
-   If never fetched, render blank for that element and show editor
    error; rest of content continues.
-   Detect ETag/Last-Modified where available; otherwise TTL and content
    hash. Re-render only if actual image changes.
-   Protect against SSRF, unsafe redirects, oversized responses, long
    timeouts, non-image responses, and decompression/resource bombs.
-   Repeated failures keep last good image, log, and notify under global
    error policy; send recovery notice when resolved.

## 15. Queue processing, monitoring, and notifications for failures

-   Use Laravel Queue.
-   Priorities:
    -   High: queued display-triggered work, including retries.
    -   Normal: manual content render and normal data-source updates.
    -   Low: mass rebuild, cleanup, maintenance.
-   Configure worker counts separately per priority.
-   Configure max retries, backoff (exponential), timeouts, and max
    parallel jobs centrally; retry settings may differ by job type.
-   Dashboard shows active/free/waiting/running/failed counts and
    utilization per priority.
-   Monitor queue automatically; configurable long-wait and overload
    thresholds.
-   Queue warnings may email Admins; each Admin can configure email
    preferences subject to global master settings.
-   Email categories include queue overload/warnings, failed rendering,
    unreachable data sources, critical storage, and other critical
    system issues.
-   Edit users receive render-problem emails only for contents assigned
    to them.
-   Normal rendering failure email only after retries are exhausted;
    critical rendering failures immediately.
-   Email includes content link, short error, timestamp, and failed
    attempt count; no secrets.
-   Recovery/clearance email goes to prior recipients who still have
    access when resolved. Do not send reminders or recovery emails to
    Edit users whose content assignment has been removed.
-   Repeat unresolved error emails using centrally configurable rate
    limiter; defaults: critical every 4 hours, other errors every 24
    hours. No per-user interval.
-   Stop repeated emails when resolved; send recovery email.
-   Admin dashboard lists unresolved errors with status, duration,
    last/next notification, recipients, and direct link. No
    acknowledge/known-error workflow.
-   Retain error history indefinitely; search/filter by content,
    category, period, status, and free text.
-   Admin detail shows stacktrace, related logs, timeline, job/render
    info, content/config, and masked secrets.
-   Admin can retry an individual failed rendering job after fixing the
    cause; keep original history and log each attempt separately.
-   Admin can retry all failed rendering jobs for one content with count
    and confirmation.
-   Admin can globally retry all failed rendering jobs only, with count
    and explicit confirmation. All such retries use Low priority. Do not
    add a separate concurrency cap; preserve original job history.
    Exclude non-render jobs.
-   Admin may permanently remove failed jobs from the visible failed-job
    list with confirmation and audit; preserve technical error
    details/history.

## 16. Content overview, setup view, and dashboard

### Content overview

-   Core columns for all authorized users: Name, Content ID, unrotated base
    size, Active/Inactive status, Last changed timestamp, Last edited by.
-   Do not show assigned users or creator in the overview; show those in
    content management.
-   Admin overview additionally identifies orphaned contents and reason.
-   Inactive contents remain visible with badge/filter.
-   Table and tile/grid modes; save preference per user.
-   Tiles are same size and show the last successful unrotated overview
    preview, including QR/barcodes. Fit/contain
    without distortion, neutral fill/placeholder when absent.
-   The overview preview is shared among users who have access and updates
    only after saving the layout and successfully generating the preview.
-   Show the unrotated base size; do not show rotation values in overview.
-   Show the Settings button directly in rows/tiles for users with Edit or
    Delete permission on the content. Users with Delete but not Edit can
    view settings read-only. Show the Editor button only to users with Edit
    permission; the content name is not a link.
-   Search content name and tags for all users; Admin may additionally
    search creator and assigned users.
-   Search only returns accessible contents (Admin sees all).
-   Live search with debounce; X clears search.
-   Filters are combinable; one "Clear filters" action resets them.
-   Default sort: last changed newest first. Other supported sorts:
    name, creation date, status.
-   No personal sort preference required.
-   Content names need not be unique.
-   Stable URL uses ID only, e.g. `/contents/{content}/editor`.

### Content detail and navigation

-   Integrate sections into starter kit navigation/page conventions, not
    custom tabs.
-   Sections include Overview, Editor, Data Sources, Assigned Users, API
    Keys, Rendering & Status.
-   Hide navigation items based on permissions; enforce server-side too.
-   Use stable ID routes and route model binding.

### Setup view

-   Route `/setup`.
-   Setup users see assigned contents; Admin sees all.
-   One overview with active/inactive filters.
-   Show content name/status, final image preview, fixed content
    resolution, content rotation, assigned keys with
    name/description.
-   No QR codes in setup view.
-   Full key reveal only after valid Elevation.
-   Print whole overview or one content; optimize print with content
    separators and mark inactive contents.
-   Keys masked by default; per-key Show/Hide and Show all/Hide all.
-   On Elevation expiry, remask.
-   Print output respects current visibility state: only revealed keys
    print in full.

### Personal dashboard

-   Permission-aware dashboard.
-   Users see assigned/recent contents, notifications, and relevant
    tasks.
-   Admin sees system status.
-   Widgets can be shown/hidden/reordered; persist per-user preferences.
-   Personal content favorites and recently opened contents.
-   No custom shortcuts.
-   User sees understandable status for errors affecting accessible
    contents, without technical secrets.
-   Polling every 60 seconds; immediate refresh on page open and tab
    focus/return.
-   New users get a permission-dependent default dashboard.
-   If permission is lost, inaccessible widgets are hidden but
    preferences retained and restored if permission returns.
-   No artificial widget count cap.

## 17. Content deletion and assignment notifications

### Permanent content deletion

-   No bulk content deletion.
-   Delete is permanent; no recycle bin.
-   Admin and Delete users follow the same deletion behavior.
-   Explicit confirmation required; no need to type content name.
-   No Elevation required for ordinary content deletion.
-   Delete user may delete assigned content even if other users/API keys
    are assigned; confirmation shows counts of affected users and keys.
-   On accepted deletion, content immediately becomes unavailable and
    cannot be served or edited.
-   Cancel pending jobs; safely stop running jobs; ensure no job can
    recreate deleted content.
-   Clean content-specific temp files, uploads, external cache no longer
    used elsewhere, and generated files.
-   Shared caches remain if other contents still use them.
-   If DB deletion succeeds but storage deletion fails, DB deletion
    remains permanent. Queue cleanup jobs, log/retry failures, and show
    orphan files to Admin.
-   Preserve historical audit/actor metadata.
-   Notify every user assigned at deletion time by In-App notification
    only, with content name and deletion time. Do not separately notify
    creator if no longer assigned.

### Assignment notifications

-   When a user is assigned to a content, send In-App notification.
-   When removed, send In-App notification explaining access was
    revoked.
-   Do not notify original users when content is duplicated.

## 18. Audit logging, system status, and storage

### Audit log

-   Admin-only.
-   Indefinite retention.
-   No export.
-   Search/filter by user, action/event, affected object, date range,
    and free text.
-   Record user creation, suspension, reactivation, deletion; permission
    changes; content assignment changes; API key
    creation/rotation/revocation/status; MFA elevation and full-key
    access; login and failed login; content activation/deactivation and
    other important changes.
-   Never record passwords, tokens, full API keys, OAuth secrets, or
    private credentials.
-   Preserve actor snapshots when users are disabled/deleted.

### Admin dashboard

Show: - Queue status and failed jobs. - Last/next scheduled rendering. -
Active/inactive/orphaned content counts. - Cache/storage usage. -
Rendering errors and recent messages. - External source status. -
Storage category use and cleanup status. - Display/API statistics. -
Unknown display colors.

### Storage

-   Use Laravel Storage abstraction and DB metadata (hash, path,
    status); avoid storing file blobs in database.
-   Portable S3-compatible storage.
-   Temporary upload cleanup scheduler; default retention 24 hours,
    configurable centrally, and protect active uploads/sessions.
-   Storage overview: total usage, images, temporary uploads, finished
    renders, display outputs, cache, temporary render files, system
    files, due cleanup, last/next cleanup.
-   Admin can manually clean temporary files, protecting active
    sessions.
-   Detect orphaned image files not associated with an image element;
    list name, size, age. Do not auto-delete; Admin manually cleans with
    confirmation.
-   Admin can clear entire render cache while retaining originals,
    configuration, saved finished renderings, and permanent files; remove
    only regenerable cache data.
-   Admin can delete one saved finished rendering to force recreation next
    render; config/assets unchanged.
-   Admin can queue rebuild of all finished renderings, show
    progress/status, retry failures, and retain old finished render until
    new one succeeds.
-   Do not globally prebuild every display-specific variant.
-   Scheduler cleans old temp render files and stale regenerable cache.
    Retention centrally configurable; protect active jobs and necessary
    originals/config/overview preview.
-   Deactivation retains last successful overview preview and original
    assets as specified.

## 19. Locale, timezones, and language

-   UI is English only.
-   Default content language is English.
-   Content language choices: German, English, Individual.
-   Individual permits per-element German/English choice.
-   If content language is German or English, hide the element language
    selector.
-   System-generated text follows content language.
-   UI profile date/time/number preferences do not affect e-paper
    output.
-   System timezone configured via `APP_TIMEZONE`, default
    `Europe/Vienna`.
-   Store timestamps in UTC.
-   Display system-wide logs, queue events, errors, and Admin statistics
    in configured system timezone.
-   User timezone is independently configurable, default
    `Europe/Vienna`.
-   Content/date-time element timezone defaults to system timezone but
    may be overridden per element using IANA timezone.
-   Respect daylight saving time.
-   Calendar timezone rules are described in the calendar section.
-   Weather units are per weather element; global defaults apply only to
    new elements.

## 20. Testing and acceptance criteria

### Test coverage and layers

-   Target 100% coverage for own application code.
-   Unit tests for domain rules, transforms, normalizers, color
    conversion, permissions, hashing, cache identity, and time behavior.
-   Feature tests for routes, Livewire actions, authorization,
    validation, database behavior, jobs, notifications, and API
    responses.
-   Integration tests for storage, queue, cache, external sources, image
    drivers, and display API compatibility.
-   Browser/UI tests for critical flows: login, MFA, elevation,
    permissions, content create/edit/delete, editor preview/save,
    conflict handling, setup key reveal, migration/recovery, and
    notifications.
-   E2E tests where useful.
-   CI runs all tests and quality checks on commits/PRs.

### Rendering acceptance tests

-   Golden-master pixel-perfect comparisons with no tolerance.
-   GD is the mandatory baseline.
-   Include all major element types and pipeline stages.
-   Ensure one-pixel geometry remains one pixel where configured.
-   Ensure no global supersampling blurs pixel-perfect content.
-   Verify rotation coordinate transforms and display-size compatibility
    after rotation.
-   Verify exact dimension compatibility and that reordered matching color
    names map to the right planes.
-   Verify requests missing any content color are rejected; additional display
    colors are allowed and their planes are empty, including unknown colors.
-   Verify palette conversion/dithering, element ordering and sharp
    undithered QR/barcodes in the finished image.
-   Verify content color restrictions, white element colors, fixed white
    background, binary image transparency and removal of embedded
    color-profile metadata.
-   Verify both true-color editor previews and final display-palette
    preview stay in the editor, render at content resolution, and can be
    opened at original size; verify the border appears only when requested.
-   Verify the overview uses its own reduced display preview including codes
    and changes only after saving the layout.
-   Verify an uncached or stale live content is rendered before EPD2
    generation, while a valid render with a missing transfer is only
    encoded. Verify scheduled content keeps its last successful render
    until due and renders on request when none exists.
-   Verify a request with reordered planes reuses the finished rendering
    and only generates the corresponding EPD2 transfer if needed.
-   Verify manual and scheduled renders do not pre-generate EPD2.
-   Verify last-good output is retained on failures.
-   Verify the first failed render on a display request serves a compatible
    last-good output, including generating a missing plane-order/version
    transfer from its own snapshot. Verify a missing or incompatible
    finished render returns HTTP 404. Verify failure reporting and retries
    remain active without a separate fallback-delivery log entry.
-   Verify 50 MB hard limit behavior.
-   Verify layout writes and editor previews do not acquire rendering locks,
    and expensive rendering/encoding runs outside content row transactions.
-   Verify an edit from X to Y during display rendering lets X finish without
    replacing Y's saved inputs or current render pointer; subsequent requests use Y.

### API acceptance tests

-   Verify request/response and error cases against the Auto E-Paper Display
    HTTP interface and applicable EPD2 specifications.
-   Verify API key/content ID validation, exact protocol status/error
    behavior, and hash semantics.
-   Verify the internal shared content hash changes when a QR/barcode-only
    change alters finished pixels and is independent of the requested
    display variant.
-   Verify the API image hash equals SHA-256 of the exact EPD2 body,
    including the header, for every display variant.
-   Verify a missing display variant is generated directly and concurrent
    requests for identical effective inputs perform only one generation
    and reuse its result.
-   Verify inactive content and invalid key responses comply with the
    HTTP interface and this project's requirements.
-   Verify older issued response IDs still deliver their original bytes after
    a new render, until normal expiry or content deactivation/deletion.

### Security acceptance tests

-   Test every permission combination, including Admin plus retained
    independent permissions.
-   Test assignment access and orphan rules.
-   Test IDOR protection.
-   Test MFA required for Admin and Elevation-protected actions.
-   Test Elevation expiry/session binding/logout and cross-tab
    synchronization.
-   Test last active Admin invariant.
-   Test rate limiting and that successful requests are not blocked by
    invalid-attempt limits.
-   Test queue job actor snapshot and continued execution after
    initiating user loses permission or is deleted.
-   Test secret masking in UI, logs, emails, and diagnostics.
-   Test safe external URL fetching and SSRF defenses.
-   Test deletion races so jobs cannot recreate deleted content.

## 21. Configuration and documentation

-   All secrets and environment-specific values come from `.env` and
    Laravel config.
-   No secrets in source code or committed config.
-   Keep `.env.example` complete with safe placeholders and no real
    secrets.
-   Validate required configuration at appropriate startup/operation
    boundaries.
-   Centralize configurable values in Laravel config/database-backed
    Admin settings as specified. Do not make security rate limits
    Admin-configurable where this document says they are fixed in code.
-   Use `APP_TIMEZONE` with default `Europe/Vienna`.
-   Root `README.md` must briefly describe the project, its currently
    available features, production prerequisites and installation, and
    essential display API information. Link to the documentation index
    for technical details, local development, and tests rather than
    documenting internal implementation details in the README.
-   Maintain technical documentation for modules, rendering pipeline,
    display protocol integration, queues, external data sources,
    permissions, and security flows.

## 22. Explicit non-goals and prohibited shortcuts

Do not implement: - WorkOS. - Flux Pro. - Vue or React. - A graphical
canvas/drag-and-drop editor. - SVG-based parallel renderer in the
initial version. - Video or animated image elements. - Arbitrary
code/scripts in content expressions or visibility conditions. - Reusable
shared element templates. - Content version history or restore. - A
content recycle bin. - Local or server-side editor autosave/drafts. -
WebSockets. - Manual per-source refresh buttons or individual source
cache clearing. - Public API endpoints beyond the existing display
protocol. - Mandatory Imagick
or libvips. - Global supersampling/downsampling as the standard
rendering method. - Direct SQL. - Hidden automatic preview generation.

## 23. Implementation priority and delivery discipline

Implement in dependency-aware stages, not as one large untested change:

1.  Repository/starter-kit and Auto E-Paper Display protocol analysis
    and architecture map.
2.  Authentication, user model, permissions, policies, MFA/elevation,
    sessions, and audit foundation.
3.  Content domain, assignments, tags, CRUD, duplication, and
    navigation.
4.  Editor configuration model, element forms, optimistic locking,
    optional layout preview, and conflict UX.
5.  Finished content rendering engine, raster/text elements, image
    normalization, color management, QR/barcodes, and golden-master tests.
6.  Content palette configuration, logical colors, and display compatibility.
7.  Cache/hash lifecycle, queue orchestration, scheduled/live rendering,
    storage cleanup.
8.  Display API compatibility and statistics.
9.  External data source modules: weather, RSS/Atom, calendars, external
    images, charts.
10. Notifications, Admin dashboards, setup view, storage/error tooling,
    user profile/export.
11. Accessibility, browser tests, performance hardening, documentation,
    and full CI acceptance.

For every stage: - Identify dependencies and existing code to reuse. -
State the intended design briefly before broad changes. - Implement
migrations, models, services, policies, UI, jobs, and tests
coherently. - Run targeted tests and quality checks. - Resolve failures
before moving on. - Update documentation. - Do not silently relax
acceptance criteria to make tests pass. - If an actual conflict or
missing product decision is discovered, stop and ask the user rather
than inventing a rule.
