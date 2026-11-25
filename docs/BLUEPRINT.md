# Campus Lost & Found - Blueprint (single source of truth)

> Every human and every AI tool reads this file BEFORE writing code.
> If the code and this file disagree, the file wins. If you must change something here, change the file FIRST, then the code.
> Diagrams are Mermaid: GitHub renders them automatically. For the paper, paste the code into mermaid.live or redraw in draw.io.

---

## 1. Stack and hard constraints

| Layer | Choice |
|---|---|
| Server | XAMPP / Laragon (Apache + PHP 8.x) |
| Database | MySQL, accessed only through PDO prepared statements |
| Front-end | HTML5, CSS3, vanilla JavaScript (no frameworks) |
| Libraries | None. No Composer packages and no CDN scripts unless both devs agree |
| Charset | utf8mb4 everywhere |

## 2. Roles and permissions

| Action | Guest | Member (student/teacher/staff) | Admin |
|---|---|---|---|
| Browse approved items (private details hidden) | yes | yes | yes |
| See item contact / full details | no | yes | yes |
| Register / log in | yes | - | - |
| Report lost / post found item | no | yes | yes |
| Edit or delete OWN pending posts | no | yes | yes |
| Submit a claim | no | yes (not on own item) | yes |
| Approve or reject reports | no | no | yes |
| Approve or reject claims, mark Returned | no | no | yes |
| Manage users, categories, locations | no | no | yes |

## 3. Status model (exact strings, never invent new ones)

`items.type`   : `lost` | `found`
`items.status` : `pending` | `approved` | `rejected` | `claimed` | `returned` | `archived`
`claims.status`: `pending` | `approved` | `rejected`
`items.kept_at`: `with_finder` | `at_office` (found items only)

`type` (lost or found) and `status` (where it is in the process) are two separate columns. Never mix them.

## 4. Design flow (end to end)

```mermaid
flowchart TD
  subgraph MEM["Campus member"]
    A1["Register / log in"] --> A2{"Lost or found?"}
    A2 -->|"Lost"| A3["Report lost item"]
    A2 -->|"Found"| A4["Post found item and where it is kept"]
    A5["Browse and search approved items"] --> A6["Submit claim with proof"]
    A9["Pick up item at the office with school ID"]
  end
  subgraph SYS["System"]
    S1["Validate and save item as pending"]
    S2["Item shown in listings (approved)"]
    S3["Claim saved as pending"]
    S4["Item marked claimed"]
    S5["Item marked returned and dated"]
  end
  subgraph ADM["Admin / office"]
    D1{"Approve report?"}
    D2{"Proof matches?"}
    D3["Hand over item"]
  end
  A3 --> S1
  A4 --> S1
  S1 --> D1
  D1 -->|"Yes"| S2
  D1 -->|"No"| R1["Report rejected, shown in My Posts"]
  S2 --> A5
  A6 --> S3
  S3 --> D2
  D2 -->|"Yes"| S4
  D2 -->|"No"| R2["Claim rejected"]
  S4 --> A9
  A9 --> D3
  D3 --> S5
```

## 5. Use case diagram

```mermaid
flowchart LR
  G(["Guest"])
  M(["Campus member"])
  AD(["Admin"])
  subgraph SYS["Campus Lost and Found System"]
    UC1(("Browse items"))
    UC2(("Register / Log in"))
    UC3(("Report lost item"))
    UC4(("Post found item"))
    UC5(("Search and filter"))
    UC6(("Submit claim"))
    UC7(("Track my posts and claims"))
    UC8(("Approve / reject report"))
    UC9(("Verify claim"))
    UC10(("Mark item returned"))
    UC11(("Manage users, categories, locations"))
    UC12(("View dashboard and reports"))
  end
  G --- UC1
  G --- UC2
  M --- UC2
  M --- UC3
  M --- UC4
  M --- UC5
  M --- UC6
  M --- UC7
  AD --- UC8
  AD --- UC9
  AD --- UC10
  AD --- UC11
  AD --- UC12
  AD --- UC2
```

## 6. Class diagram

```mermaid
classDiagram
  class User {
    +int id
    +string school_id
    +string full_name
    +string email
    -string password_hash
    +string role
    +string contact_no
    +register()
    +login()
    +logout()
  }
  class Item {
    +int id
    +string type
    +string title
    +string description
    +date date_lost
    +date date_found
    +string kept_at
    +string photo_path
    +string status
    +create()
    +updateOwn()
    +deleteOwn()
    +approve()
    +reject()
    +markReturned()
  }
  class Category {
    +int id
    +string name
  }
  class Location {
    +int id
    +string name
  }
  class Claim {
    +int id
    +string proof_details
    +string status
    +datetime reviewed_at
    +submit()
    +approve()
    +reject()
  }
  class Notification {
    +int id
    +string message
    +bool is_read
  }
  User "1" --> "0..*" Item : reports
  User "1" --> "0..*" Claim : submits
  User "1" --> "0..*" Claim : reviews as admin
  User "1" --> "0..*" Notification : receives
  Category "1" --> "0..*" Item : groups
  Location "1" --> "0..*" Item : happened at
  Item "1" --> "0..*" Claim : receives
```

## 7. Entity relationship diagram (matches sql in section 12)

```mermaid
erDiagram
  USERS ||--o{ ITEMS : "reports"
  USERS ||--o{ CLAIMS : "submits"
  USERS ||--o{ NOTIFICATIONS : "receives"
  CATEGORIES ||--o{ ITEMS : "groups"
  LOCATIONS ||--o{ ITEMS : "happened at"
  ITEMS ||--o{ CLAIMS : "receives"
  USERS {
    int id PK
    string school_id UK
    string full_name
    string email UK
    string password_hash
    string role
    string contact_no
    datetime created_at
  }
  CATEGORIES {
    int id PK
    string name UK
  }
  LOCATIONS {
    int id PK
    string name UK
  }
  ITEMS {
    int id PK
    int user_id FK
    int category_id FK
    int location_id FK
    string type
    string title
    string description
    string location_note
    date date_lost
    date date_found
    string kept_at
    string photo_path
    string status
    datetime returned_at
    datetime created_at
    datetime updated_at
  }
  CLAIMS {
    int id PK
    int item_id FK
    int claimant_id FK
    string proof_details
    string status
    int reviewed_by FK
    datetime reviewed_at
    datetime created_at
  }
  NOTIFICATIONS {
    int id PK
    int user_id FK
    string message
    bool is_read
    datetime created_at
  }
```

## 8. Sequence diagram: submit and verify a claim

```mermaid
sequenceDiagram
  actor Member
  participant Page as PHP pages
  participant Src as src functions
  participant DB as MySQL
  actor Admin
  Member->>Page: Open item, write proof, submit
  Page->>Src: require_login(), claim_create()
  Src->>DB: INSERT claim (status pending)
  DB-->>Src: claim id
  Src-->>Page: ok
  Page-->>Member: Claim sent, waiting for review
  Admin->>Page: Open admin claims page
  Page->>Src: require_admin(), claims_pending()
  Src->>DB: SELECT pending claims with item
  DB-->>Page: rows
  Admin->>Page: Approve or reject
  Page->>Src: claim_review()
  Src->>DB: UPDATE claim, UPDATE item status to claimed
  Admin->>Page: Mark returned at pickup
  Page->>Src: item_set_status(returned)
  Src->>DB: UPDATE item status and returned_at
```

## 9. Item lifecycle (state diagram)

```mermaid
stateDiagram-v2
  [*] --> pending : member submits report
  pending --> approved : admin approves
  pending --> rejected : admin rejects
  approved --> claimed : admin approves a claim
  claimed --> approved : claim cancelled or no-show
  claimed --> returned : owner picks up item
  approved --> archived : unclaimed for too long (optional)
  returned --> [*]
  rejected --> [*]
```

## 10. Architecture (layers - this is what keeps two devs and several AIs compatible)

```mermaid
flowchart LR
  B["Browser: HTML, CSS, JS"] --> P["public/ pages (thin)"]
  P --> T["templates/ header, footer, nav"]
  P --> S["src/ functions (ALL SQL lives here)"]
  S --> C["config/db.php (PDO)"]
  C --> M[("MySQL")]
  P --> U["uploads/ photos"]
```

Layer rules:
1. `public/` pages only: read input -> call `src/` functions -> include a template. No SQL here.
2. `src/` functions only: logic and SQL. They never echo HTML and never redirect. They return arrays.
3. `templates/` only: shared HTML pieces.
4. Pages never call each other's internals; they talk through `src/` function signatures (section 13).

## 11. Folder structure and file ownership

One file = one owner. Only the owner edits it. If you need a change in someone else's file, ask them (or open a PR they review).

```
lostfound/
├── AGENTS.md                      [Both]   rules for any AI tool
├── docs/
│   ├── BLUEPRINT.md               [Both]   this file
│   └── CHANGELOG.md               [Both]   one line per change
├── sql/
│   ├── schema.sql                 [Dev A]  real database structure
│   ├── seed.sql                   [Dev A]  category and location choices
│   ├── upgrade_item_logs.sql      [Dev A]  additive history migration and legacy event backfill
│   └── upgrade_edit_delete.sql    [Dev A]  adds the report_edited and report_withdrawn history events
├── config/
│   ├── config.php                 [Dev A]  constants (BASE_URL, upload limits)
│   └── db.php                     [Dev A]  PDO connection: db()
├── src/
│   ├── helpers.php                [Dev A]  e(), redirect(), flash, csrf
│   ├── auth.php                   [Dev A]  login, logout, current_user, require_*
│   ├── users.php                  [Dev A]  register, profile
│   ├── lookups.php                [Dev A]  categories_all(), locations_all()
│   ├── uploads.php                [Dev A]  photo upload and validation
│   ├── items_member.php           [Dev A]  create / edit / delete own items
│   ├── items_public.php           [Dev B]  search, get, recent
│   ├── items_admin.php            [Dev B]  pending list, set status, dashboard counts
│   └── claims.php                 [Dev B]  create, list, review
├── templates/
│   ├── header.php  footer.php  nav.php   [Dev A]
├── public/
│   ├── index.php login.php register.php logout.php      [Dev A]
│   ├── report.php (type=lost|found) my_posts.php edit_post.php change_password.php   [Dev A]
│   ├── browse.php item.php claim.php my_claims.php       [Dev B]
│   ├── admin/ dashboard.php items.php claims.php         [Dev B]
│   ├── admin/ users.php lookups.php reports.php          [Dev B]
│   ├── admin.php login.php                                [Database-backed admin dashboard and login]
│   └── assets/ css/style.css theme.css  images/              [Dev A: base style, Dev B: own files css/b-*.css js/b-*.js]
└── uploads/                       photos (no PHP execution allowed here)
```

## 12. Database schema (source of truth is sql/schema.sql)

```sql
CREATE TABLE users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  school_id VARCHAR(30) NOT NULL UNIQUE,
  full_name VARCHAR(100) NOT NULL,
  email VARCHAR(120) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('student','teacher','staff','admin') NOT NULL DEFAULT 'student',
  contact_no VARCHAR(20) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE categories (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(50) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE locations (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  category_id INT NOT NULL,
  location_id INT NOT NULL,
  type ENUM('lost','found') NOT NULL,
  title VARCHAR(120) NOT NULL,
  description TEXT NOT NULL,
  private_details TEXT NULL,            -- found items only: seen by the admin, never shown publicly
  location_note VARCHAR(150) NULL,
  date_lost DATE NULL,
  date_found DATE NULL,
  kept_at ENUM('with_finder','at_office') NULL,
  photo_path VARCHAR(255) NULL,
  status ENUM('pending','approved','rejected','claimed','returned','archived') NOT NULL DEFAULT 'pending',
  returned_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id),
  FOREIGN KEY (category_id) REFERENCES categories(id),
  FOREIGN KEY (location_id) REFERENCES locations(id),
  INDEX idx_status_type (status, type),
  INDEX idx_date_lost (date_lost),
  INDEX idx_date_found (date_found),
  CHECK (
    (type = 'lost' AND date_lost IS NOT NULL AND date_found IS NULL)
    OR (type = 'found' AND date_found IS NOT NULL AND date_lost IS NULL)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE claims (
  id INT AUTO_INCREMENT PRIMARY KEY,
  item_id INT NOT NULL,
  claimant_id INT NOT NULL,
  proof_details TEXT NOT NULL,
  status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  reviewed_by INT NULL,
  reviewed_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (item_id) REFERENCES items(id),
  FOREIGN KEY (claimant_id) REFERENCES users(id),
  FOREIGN KEY (reviewed_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE item_logs (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  item_id INT NOT NULL,
  claim_id INT NULL,
  actor_user_id INT NULL,
  event_type ENUM(
    'report_created','item_approved','item_rejected','claim_submitted',
    'claim_approved','claim_rejected','item_returned','outcome_found',
    'outcome_never_found','item_archived','report_edited','report_withdrawn'
  ) NOT NULL,
  claim_date DATETIME NULL,
  details VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (item_id) REFERENCES items(id),
  FOREIGN KEY (claim_id) REFERENCES claims(id),
  FOREIGN KEY (actor_user_id) REFERENCES users(id),
  INDEX idx_item_logs_item_created (item_id, created_at),
  INDEX idx_item_logs_claim (claim_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE notifications (          -- optional, build last
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  message VARCHAR(255) NOT NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE login_attempts (          -- failed logins, used to limit guessing
  id INT AUTO_INCREMENT PRIMARY KEY,
  identifier VARCHAR(120) NOT NULL,
  ip_address VARCHAR(45) NOT NULL,
  attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_login_identifier (identifier, attempted_at),
  INDEX idx_login_ip (ip_address, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

## 13. Function contracts (do NOT change a signature; add a new function instead)

Conventions: functions never echo and never redirect. They return plain arrays. On failure they return `['ok' => false, 'errors' => [..]]`.

| File | Function | Returns |
|---|---|---|
| config/db.php | `db(): PDO` | shared PDO connection |
| helpers.php | `e(string $s): string` | HTML-escaped text (use on EVERY output) |
| helpers.php | `redirect(string $path): never` | sends Location header and exits |
| helpers.php | `flash_set(string $type, string $msg): void` / `flash_get(): array` | one-time messages |
| helpers.php | `csrf_field(): string` / `csrf_check(): void` | hidden input / abort on bad token |
| auth.php | `current_user(): ?array` | logged-in user row or null |
| auth.php | `require_login(): void` / `require_admin(): void` | redirect or 403 if not allowed |
| auth.php | `login_user(string $id_or_email, string $password): bool` | true on success |
| auth.php | `logout_user(): void` | destroys session |
| users.php | `register_user(array $data): array` | `['ok'=>bool,'errors'=>[],'id'=>int]` |
| users.php | `user_change_password(int $user_id, string $current_password, string $new_password, string $confirm_password): array` | `['ok'=>bool,'errors'=>[field=>message]]`, new password 8 to 72 characters |
| lookups.php | `categories_all(): array` / `locations_all(): array` | rows `[id,name]` |
| items_member.php | `item_form_options(): array` | category and location rows for report forms |
| uploads.php | `upload_photo(array $file): array` | `['ok'=>bool,'path'=>string,'errors'=>[]]` |
| items_member.php | `item_create(int $user_id, array $data): array` | `['ok','errors','id']`, status always `pending` |
| items_member.php | `items_by_user(int $user_id): array` | all items of that user, newest first |
| items_member.php | `item_get_own(int $item_id, int $user_id): ?array` | one report of that user for the edit form, or null |
| items_member.php | `item_update_own(int $item_id, int $user_id, array $data): array` | `['ok','errors']`; owner only, only while status is pending; writes `report_edited` to the history |
| items_member.php | `item_delete_own(int $item_id, int $user_id): bool` | owner only, only while pending; the report is archived (not removed) and `report_withdrawn` is written to the history; it no longer shows in `items_by_user()` |
| items_member.php | `item_mark_found_by_owner(int $item_id, int $user_id): bool` | owner of a LOST report says "I already found this item"; works while the report is pending or approved; the report is archived (not removed), `report_withdrawn` is written to the history, and it no longer shows in `items_by_user()` or on the site |
| items_public.php | `items_search(array $filters, int $page = 1, int $per_page = 12): array` | `['rows'=>[],'total'=>int]`, approved only |
| items_public.php | `item_get(int $id): ?array` | one item with category and location names |
| items_public.php | `items_recent(string $type, int $limit = 4): array` | latest approved items of that type |
| claims.php | `claim_create(int $item_id, int $claimant_id, string $proof): array` | `['ok','errors','id']` |
| claims.php | `claims_by_user(int $user_id): array` | the user's claims with item titles |
| claims.php | `claims_pending(): array` | pending claims with item and claimant |
| claims.php | `claim_review(int $claim_id, int $admin_id, string $decision): array` | decision = `approved` or `rejected`; approving also closes the other pending claims for the same item (each claimant is told) |
| items_admin.php | `items_admin_all(): array` | all reports with their claims, claimant school IDs, and claim statuses |
| items_admin.php | `item_logs_all(): array` | append-only report, claim, outcome, and return events |
| items_admin.php | `items_pending(): array` | items waiting for review |
| items_admin.php | `item_set_status(int $id, string $status, int $admin_id): array` | allows pending -> approved/rejected and claimed -> returned |
| items_admin.php | `item_record_outcome(int $id, int $admin_id, string $outcome): array` | after 3 months from date_lost, records found/never_found and archives the report |
| items_admin.php | `dashboard_counts(): array` | counts per status and type: `['lost' => ['approved' => n, ...], 'found' => [...]]`; not used by a page yet, ready for the admin or home page |
| items_admin.php | `item_admin_remove(int $item_id, int $admin_id, string $reason): array` | admin removes an APPROVED post (spam, wrong info): archived, pending claims closed and claimants told, the poster gets the reason, history `item_archived` |
| items_admin.php | `item_release_claim(int $item_id, int $admin_id): array` | the approved claimant did not collect the item: claimed -> approved again, the approved claim becomes rejected, claimant is notified, history written (`claim_rejected`) |
| items_member.php | `item_withdraw_found(int $item_id, int $user_id): array` | finder withdraws their own APPROVED found post (e.g. returned it themselves): archived, pending claims closed, history `report_withdrawn`; refused while status is `claimed` |
| claims.php | `claims_close_pending(PDO $connection, int $item_id, int $actor_id, ?int $reviewer_id, string $details, string $notice): int` | internal helper: closes all pending claims of an item inside the caller's transaction |
| auth.php | `login_throttle_wait(string $identifier): int`, `login_throttle_fail(string $identifier): void`, `login_throttle_reset(string $identifier): void` | 5 wrong tries per account or 60 per computer lock login for 15 minutes (uses `login_attempts`; falls back to a session limit if the table is missing) |
| items_member.php | `items_possible_matches(int $item_id, int $user_id, int $limit = 4): array` | suggestions for the owner of an approved report: opposite type, same category, dates that make sense, scored by same location and similar name; shown on item.php to the owner only |
| items_admin.php | `admin_action_count(): int` | number of items that need admin action (pending reports, pending claims, claimed items waiting to be returned, lost reports ready for the three-month outcome); each item counted once, same rule as the note on admin.php |

`items_search` filters (all optional): `q`, `type`, `category_id`, `location_id`, `date_from`, `date_to`. The Browse page does not show date boxes; it has one "When" menu (Any time, Last 7 days, Last 30 days, Last 3 months, Last 6 months) that browse.php turns into `date_from`.

## 14. Page map

| Page | Who can open | Owner |
|---|---|---|
| index.php | everyone | Dev A |
| login.php, register.php, logout.php | everyone | Dev A |
| browse.php, item.php | everyone (guests see no contact details); on item.php the owner of a lost report gets an "I already found this item" button instead of the Post a found item link | Dev B |
| report.php?type=lost / found | member; stores report as pending | Dev A |
| my_posts.php | member; Edit and Delete buttons on pending reports, "I already found this item" on approved lost reports | Dev A |
| edit_post.php | member, own pending reports only | Dev A |
| change_password.php | member | Dev A |
| claim.php, my_claims.php | member | Dev B |
| admin.php, admin/* | admin only; reviews database reports and records the event history | Dev B |

The home page's Recently posted section and public browse results show approved database records. Reports and claims are inserted into SQL, and every report/claim review, return, and outcome is written to `item_logs`. Lost reports remain active until an admin records `found` or `never_found` after three months from `date_lost`; recording an outcome archives the item without deleting its record.

For an existing database, import `upgrade_item_logs.sql` before using the updated pages; it safely adds the history table and backfills existing report, claim, and returned-item events. Import `seed.sql` to populate report categories, locations, demo accounts, and five approved initial items. The demo item reports are owned by the demo admin account so the demo student can submit claims for testing.

To use edit and delete on an existing database, import `sql/upgrade_edit_delete.sql` once (it adds the `report_edited` and `report_withdrawn` history events). Deleting a report archives it so the history stays complete.

Theme: colors and the home-page background photo live in `public/assets/css/theme.css` (navy blue, classic blue, and white; yellow only on the "I lost something" button and the step numbers).

## 15. Build order and who depends on whom

1. **Day 1, TOGETHER (about 2-3 hours):** sql/schema.sql + seed.sql, config, helpers, auth stubs, templates, base CSS. Commit to main. After this the structure is frozen.
2. **Then split.** Dev B does not wait for Dev A: Dev B codes against the signatures in section 13 and the seed data. Dev A first pushes working `auth.php` + `lookups.php` so Dev B can log in.
3. Merge to main at least once a day. After every merge, both pull and click through the main flow.
4. Last 2 days: no new features. Testing, bug fixes, screenshots for the paper.
