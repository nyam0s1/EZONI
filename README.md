# EZONI Farm

Monorepo for EZONI Farm. Both applications share the same PostgreSQL database
(Neon in production).

## Layout

* [`web/`](web/README.md) — PHP web application and the `/api/v1` JSON API,
  deployed to Vercel.
* [`android/`](android/README.md) — native Kotlin/Jetpack Compose Android app
  (offline cache, durable outbox, idempotent sync).

Each folder is self-contained: open `web/` for the web project and `android/`
directly in Android Studio.

## Branches

* `main` — current monorepo (web + android).
* `web` and `android` — historical single-app branches, kept only for history.

## Deployment notes

* **Web (Vercel):** the project's Root Directory must be `web` (the build files
  `vercel.json`, `package.json`, `api/` live inside `web/`).
* **Android:** build a debug APK from `android/`:

  ```powershell
  cd android
  .\gradlew.bat :app:assembleDebug
  ```

## Shared database

Production is the shared Neon PostgreSQL database. The Android app signs in
through `/api/v1` using per-device bearer tokens and retries queued writes with
`Idempotency-Key`; see [`web/API.md`](web/API.md) and
[`web/database/README.md`](web/database/README.md).
