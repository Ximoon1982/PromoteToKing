# P2K 2.17.0-A — routing architecture and compatibility contract

Baseline: qualified/promoted MS5F, source `39192eb22633a92390425343d20cf4d7f39c8a2a`.
The old source VERSION was still 2.16.5 even though the qualified slot package VERSION was 2.16.12 (the builders stamped the package). This cycle explicitly sets the source and package VERSION to 2.17.0.

This increment opens the version cycle, documents the active architecture and freezes a regression contract. It deliberately adds no routes or runtime feature changes. The first installable 2.17.0 build has only VERSION and release cache identifier changes relative to MS5F; all eight recovery-plane files retain their exact bytes.

## Current behaviour (verified in source)

| URL | Actual route and behaviour |
|---|---|
| /, /index.html | Both routers resolve index.html. Application loads Match Assistant via site-tabs.js and FindMatch.htm; explicit ui=v2/v3/v4 activates the dashboard gate. |
| /?ui=v2, /?ui=v3, /?ui=v4 | ui-version-gate.js redirects to ui-v2.html with the query; the same shell chooses the variant. |
| /ui-v2.html?ui=v3 | Current target dashboard, with public showcase for guests and member features after authentication. |
| /ui-v2.html (no supported ui) | Gate redirects to index.html; other query parameters retained. |
| /?ui=v3&adminDetail=widgets-v3 | Historical widget configuration bookmark is upgraded to v4 by the gate. Preserve this specifically. |
| /FindMatch.htm | Standalone operational assistant, also loaded by classic tabs and dashboard recommendation/dedicated frames. |
| /emailalerts[/], /guides[/], /recap2026[/username] | Explicit public and preview mappings; no changes. |
| /app/, /matchassistant/ | Not release entry points in A. Reserved for B/C, not yet advertised. |

Root routing is NOT just a DirectoryIndex setting: physical .htaccess matches root or a named P2K surface, checks preview cookie before the public router, excludes stable recovery, host-local files and sibling projects, preserves query strings, and lets the routers resolve a selected immutable tree. Preview validates the admin identity, cookie and candidate, blocks mutations and uses an isolated session status probe. Public resolves direct-root/slots state; PHP execution is allowlisted. Both currently map root to index.html. Do not divert root before F.

## Dependency inventory and proposed boundaries

- **Shell and UI selection:** index.html, ui-v2.html, assets/js/pages/ui-version-gate.js (recognises literal filename, relative redirect, dynamic dashboard-pdr/dashboard-v3 asset injection); dashboard-v2.js handles navigation parser/writer, public/admin view, data loads and preservedURL; dashboard-pdr.js and dashboard-v3.js provide variants. B must establish a single canonical application shell for current v3 while retaining legacy routes. Prefer shared modules and markup/build-time extraction over diverging copies. A future route context must distinguish official-app and legacy-shell modes explicitly; do not infer mode just from basename or ui query.
- **Nested URL resolution:** HTML script/CSS/img references, branding, site-config's routes and storage URLs, and many `new URL(relative, location.href)` calls rely on the current root-level shell. A blind rewrite to /app/ would request /app/assets, /app/server, etc. A base element alone does not repair explicit location.href resolution. B/C must resolve site-local resources against the site root (or an explicitly supplied application/asset base as appropriate), preserve externally hosted club links and avoid changing sibling projects. Use absolute URL pathnames for P2K production entry links. Qualify through real nested URLs and verify the network requests, not only direct filename tests.
- **Navigation:** dashboard-v2.js navigationFromURL and writeNavigationState retain state in query/history; preserve page, Hall/Insights subtab, table filters and sorting, My Space tab, assistant, administrative detail/category, memberView, authentication context and back/forward. Admin shell, admin session controller and tool registry hard-code ui-v2.html; they must generate routes based on current entry mode. Old links must retain legacy semantics. Include profile endpoints/modal links, standalone tools and embedded frame navigation.
- **Authentication:** assets/js/shared/real-oauth.js builds an absolute OAuth endpoint and derives return path from the current browser pathname + query; OAuthSession::safeReturn/withOAuthResult sanitize and rebuild local paths, strip transient flags, and fall back to /ui-v2.html?ui=v2. server/team-points/public/oauth.php also has that fallback. auth/callback.php and extensionless /auth/callback are on the stable recovery/authentication path: do not change the registered redirect URI or token/session transport. Preserve explicit /app/ and /matchassistant/ return paths, intended ui/page state and login/logout/view-as-member. Update default fallbacks only when appropriate, while retaining historical explicit return targets. Harden/test unsafe returns when changing this layer; no auth security policy changes in A.
- **Match Assistant:** FindMatch.htm + assets/js/pages/find-match.js + shared eligibility/analysis/preference modules are the existing implementation. index.html/site-tabs.js loads it; dashboard/match-assistant.js constructs frames with config.routes.find and same-origin postMessage, synchronises preferences/identity, reuses recommendation results and promotes the frame to dedicated mode. C should alias or adapt the same implementation at /matchassistant/ rather than duplicate ranking/eligibility logic, retain FindMatch.htm (including embed and query parameters), preserve root wrapper and frame source/session validation, and avoid additional acquisitions.
- **PRA, guides, recap, widget integration:** api/emailalerts/index.php, api/guides/index.php, server/guides/src/*.php, assets/admin/video-widget-engine.html and personal-recap.html contain literal dashboard/admin links. My Space cards link to standalone services; preserve embedded versus standalone behaviour, public guide iframe navigation and all existing bookmarks. Also check traffic/Match Assistant usage attribution (club-intelligence.js recognises /FindMatch.htm), analytics, site branding, and links emitted from API/server pages. Do not rename internal model versions or stale historical manifests just to change public terminology.
- **Release control:** .htaccess, PublicRouter.php, PreviewRouter.php, ReleaseSlotPolicy, ReleaseRuntimeTree, ReleasePreviewTree and ReleasePackageUploadInstaller are the shared/recovery plane. ReleaseControl.php's preview link is /index.html, FilesystemCleanupManager protects ui-v2.html and inspects it for legacy markers. In B/C add only exact aliases to both routing layers and qualify them under real preview and public state; do not rewrite sibling routes or expose arbitrary directories. In E add /app/ preview access from Release Control and ensure manifest/build/rollback and cleanup protect both entry points. Physical root VERSION can remain older in slots mode. Release cache key belongs to manifest and changed asset references.

The CI audit emits a line-level inventory from the exact tracked source (root application HTML/PHP, assets JS/CSS, active API/server/config/tools) for migration work. It excludes historical installers/docs and separate projects. Catalogue matches are candidates for review, not proof every line executes.

## Transition contract (not yet implemented)

| URL | A–E | F, only with explicit user approval |
|---|---|---|
| / | Existing index/Match Assistant | Same official shell as /app/ (visible URL remains /) |
| /app/ | B introduces canonical official v3 shell | Supported alias |
| /matchassistant/ | C introduces standalone assistant | Supported public route |
| /?ui=v2, /?ui=v3, /?ui=v4, /ui-v2.html?... | Existing explicit choices; retain query and compatibility | Explicit legacy/official routes continue to work |
| /index.html, /FindMatch.htm | Preserve legacy URLs | Keep bookmarks functional; decide index.html redirect semantics in D/E without breaking explicit ui choices |
| Other service and sibling URLs | Unchanged | Unchanged |

A: audit + executable baseline + VERSION 2.17.0 only.
B: official shell at /app/ with both routers, stable shared-root allowlist and asset/route resolution.
C: /matchassistant/ using existing engine; keep dashboard integration and existing old URLs.
D: migrate entry-aware links, explicit OAuth return targets, history, traffic and guides; keep old bookmarks.
E: full production qualification through /app/, guest/member/admin, mobile and mixed legacy links, real preview/promotion/rollback; update docs.
F: minimal reversible default-root route change. Keep recovery and previous qualified release available; check rollback root still serves original wrapper. No F activation without explicit approval.

## Qualification

A checks the actual shipped public/preview path helpers, route gate execution, original HTTP request transport and OAuth local-return transformations. Also executes existing route, documentation, preference, assistant and browser tests without altering them. The real cumulative installer is verified with the existing Release Control ZIP test and a byte-for-byte comparison to MS5F (allow only VERSION and cache-key substitution). No live login or live server configuration is exercised by CI; verify in Release Control preview and after promotion. At A, /app/ is intentionally unavailable, so do not qualify it yet.

Operator: upload, enable preview, open / and /?ui=v3, confirm current homepage still opens Match Assistant and existing dashboard remains accessible. Check /FindMatch.htm and one existing bookmarked page; promote, repeat with preview disabled. Do not activate the future default.
