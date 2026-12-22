# EZONI Farm for Android

Native Kotlin/Jetpack Compose client for EZONI Farm. It talks to the versioned
JSON API at `/api/v1` on the shared EZONI Farm backend and stores data locally
for offline use. The repository is a monorepo on `main`; the web source lives in
`../web`.

## Open in Android Studio

Open this `android/` folder as the project and allow Gradle to synchronize. The
app requires Android 8.0 (API 26) or newer.

## Build a debug APK

On Windows, run from this folder:

```powershell
.\gradlew.bat assembleDebug
```

The generated APK is saved to `app/build/outputs/apk/debug/app-debug.apk`. A
signed release build has not been configured yet.

The app uses the live backend at `https://ezoni-farm.vercel.app/` (web and
`/api/v1`) by default. To use another HTTPS instance, pass the
`ezoniWebBaseUrl` Gradle property; the API base becomes `<url>/api/v1`:

```powershell
.\gradlew.bat assembleDebug -PezoniWebBaseUrl=https://your-farm.example/
```

## Run the unit tests

```powershell
.\gradlew.bat testDebugUnitTest
```

The tests cover the JSON snapshot parsing used by the offline cache and the API
client's request/response handling (login, bearer auth, error envelope,
`Idempotency-Key` header, `204`, non-JSON and network failures) with a mock
server.

## How it works

### Data layer

* `data/local/FarmDatabase.kt` – SQLite (`SQLiteOpenHelper`) with two tables:
  `cache` (last successful JSON snapshot per read endpoint) and `outbox`
  (durable write queue). Room code generation is intentionally not used, which
  keeps the build free of annotation processing.
* `data/remote/EzoniApi.kt` – OkHttp client for `/api/v1`. Maps the
  `{ ok, data }` / `{ ok: false, error: { code, message, fields } }` envelope to
  typed `ApiException` and `NetworkException` errors. Sends
  `Authorization: Bearer <token>` and `Idempotency-Key` on mutations.
* `data/FarmRepository.kt` – builds the UI snapshot from the cache and owns the
  push-then-pull sync cycle.
* `data/FarmStore.kt` – app-scoped coordinator (coroutines + `StateFlow`) that
  serialises sync runs, watches connectivity and refreshes the UI.
* `data/TokenStore.kt` – stores the per-device token and cached account in the
  app's private SharedPreferences (`allowBackup="false"`). The token is cleared
  on sign-out or any `401`.

### Offline behaviour

* Reads always come from the local cache. Signing in once while online fills
  the cache; the app then starts and navigates offline.
* Writes are never sent directly from the UI. They are inserted into the outbox
  with a generated idempotency key, then a sync is attempted.
* Sync pushes pending rows in insertion order. A `2xx` deletes the row; a
  permanent client error (`400`, `403`, `404`, `409`, `422`) marks the row
  **Rejected** with the server message; `idempotency_in_progress` and network or
  server errors keep the row **Pending** for a later retry.
* After pushing, every cached read endpoint is refreshed:
  `/auth/me`, `/overview`, `/alerts`, `/animals`, `/stock`, `/produce`,
  `/sales`, `/settings`, `/reports/summary`.
* Because records created offline do not have a server id until they sync,
  dependent actions (for example selling an animal you just created while still
  offline) become available after the next successful sync. The Sync queue lists
  everything waiting or rejected.

### Backend guarantees this relies on

* Bearer tokens are opaque, per-device and expire after 90 days; a `401` means
  sign in again.
* Mutations accept `Idempotency-Key` (8–100 URL-safe characters). Retrying a
  key with the same body replays the original response; a different body is
  `409 idempotency_conflict`. The server table is `api_idempotency` in the shared
  database (`database/migrations/003_api_idempotency.sql`).
* There is no delta-sync cursor yet, so a refresh fetches full list snapshots
  (capped at 500 rows per list) and the last 30-day report summary.

### UI

* Login (username/email + password) or open the website.
* Bottom navigation: Overview, Livestock, Inventory, More.
* Livestock, Inventory and Produce lists open an action dialog per item:
  update status / sell an animal, restock / use stock, harvest / sell produce,
  plus add dialogs.
* More links to Sales ledger, Alerts, Reports, Profile, Open website and the
  Sync queue (pending and rejected writes with retry/discard).
* A status bar shows syncing, offline, pending count and rejection/error state.
