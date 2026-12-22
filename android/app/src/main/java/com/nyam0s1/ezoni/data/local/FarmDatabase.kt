package com.nyam0s1.ezoni.data.local

import android.content.ContentValues
import android.content.Context
import android.database.sqlite.SQLiteDatabase
import android.database.sqlite.SQLiteOpenHelper
import com.nyam0s1.ezoni.data.PendingMutation

/**
 * Durable on-device store for the offline cache and the write outbox.
 *
 * The cache keeps the last successful JSON snapshot of every read endpoint so
 * the app can render the farm without a connection. The outbox keeps every
 * mutation that has not reached the server yet, together with the idempotency
 * key used to make retries safe.
 */
class FarmDatabase(context: Context) : SQLiteOpenHelper(context, NAME, null, VERSION) {

    override fun onCreate(db: SQLiteDatabase) {
        db.execSQL(
            """
            CREATE TABLE cache (
                key TEXT NOT NULL PRIMARY KEY,
                payload TEXT NOT NULL,
                updated_at INTEGER NOT NULL
            )
            """.trimIndent(),
        )
        db.execSQL(
            """
            CREATE TABLE outbox (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                idempotency_key TEXT NOT NULL UNIQUE,
                method TEXT NOT NULL,
                path TEXT NOT NULL,
                body TEXT NOT NULL,
                kind TEXT NOT NULL,
                summary TEXT NOT NULL,
                created_at INTEGER NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0,
                last_error TEXT,
                failed INTEGER NOT NULL DEFAULT 0
            )
            """.trimIndent(),
        )
        db.execSQL("CREATE INDEX idx_outbox_created ON outbox (created_at)")
    }

    override fun onUpgrade(db: SQLiteDatabase, oldVersion: Int, newVersion: Int) {
        // Version 1 is the first offline schema. A future upgrade should migrate
        // the cache/outbox instead of dropping unsynced writes.
    }

    // ---- Cache ----------------------------------------------------------

    fun putCache(key: String, payload: String) {
        val values = ContentValues().apply {
            put("key", key)
            put("payload", payload)
            put("updated_at", System.currentTimeMillis())
        }
        writableDatabase.insertWithOnConflict("cache", null, values, SQLiteDatabase.CONFLICT_REPLACE)
    }

    fun getCache(key: String): String? {
        readableDatabase.query(
            "cache",
            arrayOf("payload"),
            "key = ?",
            arrayOf(key),
            null,
            null,
            null,
        ).use { cursor ->
            return if (cursor.moveToFirst()) cursor.getString(0) else null
        }
    }

    fun cacheUpdatedAt(key: String): Long {
        readableDatabase.query(
            "cache",
            arrayOf("updated_at"),
            "key = ?",
            arrayOf(key),
            null,
            null,
            null,
        ).use { cursor ->
            return if (cursor.moveToFirst()) cursor.getLong(0) else 0L
        }
    }

    // ---- Outbox ---------------------------------------------------------

    fun enqueue(
        idempotencyKey: String,
        method: String,
        path: String,
        body: String,
        kind: String,
        summary: String,
    ): Long {
        val values = ContentValues().apply {
            put("idempotency_key", idempotencyKey)
            put("method", method)
            put("path", path)
            put("body", body)
            put("kind", kind)
            put("summary", summary)
            put("created_at", System.currentTimeMillis())
            put("attempts", 0)
            put("failed", 0)
        }
        return writableDatabase.insertWithOnConflict(
            "outbox",
            null,
            values,
            SQLiteDatabase.CONFLICT_IGNORE,
        )
    }

    fun pending(includeFailed: Boolean = true): List<PendingMutation> {
        val selection = if (includeFailed) null else "failed = 0"
        readableDatabase.query(
            "outbox",
            OUTBOX_COLUMNS,
            selection,
            null,
            null,
            null,
            "id ASC",
        ).use { cursor ->
            val items = ArrayList<PendingMutation>(cursor.count)
            while (cursor.moveToNext()) {
                items.add(cursor.toMutation())
            }
            return items
        }
    }

    fun pendingCount(): Int {
        readableDatabase.rawQuery("SELECT COUNT(*) FROM outbox WHERE failed = 0", null).use { cursor ->
            return if (cursor.moveToFirst()) cursor.getInt(0) else 0
        }
    }

    fun failedCount(): Int {
        readableDatabase.rawQuery("SELECT COUNT(*) FROM outbox WHERE failed = 1", null).use { cursor ->
            return if (cursor.moveToFirst()) cursor.getInt(0) else 0
        }
    }

    fun markAttempt(id: Long, error: String?, failed: Boolean) {
        val values = ContentValues().apply {
            put("attempts", attemptsOf(id) + 1)
            put("last_error", error)
            put("failed", if (failed) 1 else 0)
        }
        writableDatabase.update("outbox", values, "id = ?", arrayOf(id.toString()))
    }

    fun delete(id: Long) {
        writableDatabase.delete("outbox", "id = ?", arrayOf(id.toString()))
    }

    fun retryFailed() {
        val values = ContentValues().apply {
            put("failed", 0)
            put("last_error", null as String?)
            put("attempts", 0)
        }
        writableDatabase.update("outbox", values, "failed = 1", null)
    }

    fun clearOutbox() {
        writableDatabase.delete("outbox", null, null)
    }

    private fun attemptsOf(id: Long): Int {
        readableDatabase.query(
            "outbox",
            arrayOf("attempts"),
            "id = ?",
            arrayOf(id.toString()),
            null,
            null,
            null,
        ).use { cursor ->
            return if (cursor.moveToFirst()) cursor.getInt(0) else 0
        }
    }

    private fun android.database.Cursor.toMutation(): PendingMutation = PendingMutation(
        id = getLong(0),
        idempotencyKey = getString(1),
        method = getString(2),
        path = getString(3),
        body = getString(4),
        kind = getString(5),
        summary = getString(6),
        createdAt = getLong(7),
        attempts = getInt(8),
        lastError = if (isNull(9)) null else getString(9),
        failed = getInt(10) == 1,
    )

    private companion object {
        const val NAME = "ezoni_farm.db"
        const val VERSION = 1
        val OUTBOX_COLUMNS = arrayOf(
            "id",
            "idempotency_key",
            "method",
            "path",
            "body",
            "kind",
            "summary",
            "created_at",
            "attempts",
            "last_error",
            "failed",
        )
    }
}
