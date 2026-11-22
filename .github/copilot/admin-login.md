# Local development user roles

Snapshot checked on 2026-11-22. Use these accounts directly; check `src/database/database.sqlite` if login or permissions do not match, since local data can change.

| Account | Role | Status |
| --- | --- | --- |
| `prazeli1@burger.software` | Admin, pricing manager | Active |
| `prazeli4@burger.software` | Admin, community manager | Active |
| `prazeli2@burger.software`, `prazeli5@burger.software` | Content manager, community manager | Active |
| `prazeli6@burger.software`, `prazeli7@burger.software` | Regular user | Active |
| `prazeli8@burger.software` | Owner of Leto 2026 and Zima 2026/2027 | Active |
| `prazeli9@burger.software` | Owner of Prazelenina (Park u vody) | Active |
| `admin@prazelenina.burger.software` | Regular user | Deactivated |
| `prazeli3@burger.software` | Regular user | Deactivated |

Do not store passwords here. When asked to log in as an admin, choose an active admin account.

Local test users share the seeded password. Find it in `src/database/migrations/2026_07_05_000000_seed_initial_admin_user.php`; do not copy it into this note.
