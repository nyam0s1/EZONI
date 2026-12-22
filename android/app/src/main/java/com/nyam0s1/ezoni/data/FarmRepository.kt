package com.nyam0s1.ezoni.data

import android.content.Context
import android.os.Build
import com.nyam0s1.ezoni.BuildConfig
import com.nyam0s1.ezoni.data.local.FarmDatabase
import com.nyam0s1.ezoni.data.remote.ApiException
import com.nyam0s1.ezoni.data.remote.EzoniApi
import com.nyam0s1.ezoni.data.remote.NetworkException
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import org.json.JSONObject
import java.util.UUID

/** Result of one push + pull cycle. */
data class SyncOutcome(
    val signedIn: Boolean = true,
    val pushed: Int = 0,
    val failed: Int = 0,
    val remaining: Int = 0,
    val authExpired: Boolean = false,
    val networkError: Boolean = false,
    val error: String? = null,
) {
    val ok: Boolean get() = error == null && !authExpired
}

/**
 * Single source of truth for the app.
 *
 * Reads always come from the on-device cache, so the UI renders instantly and
 * works with no connection. Writes are appended to a durable outbox and pushed
 * in order; each push carries an Idempotency-Key so a retry cannot double-apply.
 * After a push the repository refreshes every read endpoint into the cache.
 */
class FarmRepository(context: Context) {
    private val appContext = context.applicationContext
    val tokenStore = TokenStore(appContext)
    private val db = FarmDatabase(appContext)
    private val api = EzoniApi(BuildConfig.EZONI_API_BASE_URL) { tokenStore.token }

    fun account(): Account? = tokenStore.account()
    fun isSignedIn(): Boolean = tokenStore.isSignedIn
    fun pending(): List<PendingMutation> = db.pending()
    fun pendingCount(): Int = db.pendingCount()
    fun failedCount(): Int = db.failedCount()

    suspend fun login(username: String, password: String): Account = withContext(Dispatchers.IO) {
        val device = "${Build.MANUFACTURER} ${Build.MODEL}".trim().ifEmpty { "Android device" }
        val result = api.login(username.trim(), password, device.take(100))
        val account = result.account
        tokenStore.save(result.token, result.expiresAt, account)
        if (account != null) db.putCache(KEY_ACCOUNT, account.toJson().toString())
        account ?: Account(0, username.trim(), "", "user", "active")
    }

    suspend fun logout() = withContext(Dispatchers.IO) {
        runCatching { api.logout() }
        tokenStore.clear()
    }

    /** Assemble the last cached snapshot for the UI. Never touches the network. */
    fun snapshot(): FarmSnapshot {
        val account = tokenStore.account() ?: cachedObject(KEY_ACCOUNT)?.let(Account::fromJson)
        val animals = cachedObject(KEY_ANIMALS)?.optJSONArray("items").toObjectList(Animal::fromJson)
        val stock = cachedObject(KEY_STOCK)?.optJSONArray("items").toObjectList(StockItem::fromJson)
        val produce = cachedObject(KEY_PRODUCE)?.optJSONArray("items").toObjectList(ProduceItem::fromJson)
        val sales = cachedObject(KEY_SALES)?.optJSONArray("items").toObjectList(LedgerRow::fromJson)
        return FarmSnapshot(
            account = account,
            overview = cachedObject(KEY_OVERVIEW)?.let(Overview::fromJson),
            alerts = cachedObject(KEY_ALERTS)?.let(Alerts::fromJson) ?: Alerts(),
            animals = animals,
            stock = stock,
            produce = produce,
            sales = sales,
            settings = cachedObject(KEY_SETTINGS)?.let(Settings::fromJson),
            report = cachedObject(KEY_REPORT)?.let(ReportSummary::fromJson),
            cachedAt = db.cacheUpdatedAt(KEY_OVERVIEW),
        )
    }

    /**
     * Push queued writes, then refresh every cached read endpoint.
     *
     * Network and server (5xx) failures stop the push and keep the remaining
     * rows queued for the next attempt. Validation/conflict failures (4xx)
     * are marked failed so the user can see and discard them. A `401` clears
     * the token and asks the UI to sign in again.
     */
    suspend fun sync(): SyncOutcome = withContext(Dispatchers.IO) {
        if (!tokenStore.isSignedIn) {
            return@withContext SyncOutcome(signedIn = false)
        }

        var pushed = 0
        var failed = 0
        for (mutation in db.pending(includeFailed = false)) {
            try {
                api.sendStored(
                    method = mutation.method,
                    path = mutation.path,
                    bodyText = mutation.body,
                    idempotencyKey = mutation.idempotencyKey,
                )
                db.delete(mutation.id)
                pushed++
            } catch (error: ApiException) {
                if (error.status == 401) {
                    tokenStore.clear()
                    return@withContext SyncOutcome(pushed = pushed, authExpired = true)
                }
                if (error.code == "idempotency_in_progress") {
                    // The same key is still being processed server-side; retry later.
                    db.markAttempt(mutation.id, error.message, failed = false)
                    return@withContext SyncOutcome(
                        pushed = pushed,
                        failed = failed,
                        remaining = db.pendingCount(),
                        error = error.message,
                    )
                }
                if (error.status in PERMANENT_FAILURES) {
                    db.markAttempt(mutation.id, error.message, failed = true)
                    failed++
                } else {
                    db.markAttempt(mutation.id, error.message, failed = false)
                    return@withContext SyncOutcome(
                        pushed = pushed,
                        failed = failed,
                        remaining = db.pendingCount(),
                        error = error.message,
                    )
                }
            } catch (error: NetworkException) {
                db.markAttempt(mutation.id, error.message, failed = false)
                return@withContext SyncOutcome(
                    pushed = pushed,
                    failed = failed,
                    remaining = db.pendingCount(),
                    networkError = true,
                )
            }
        }

        val pullError = refreshAllLocked()
        when (pullError) {
            AUTH_EXPIRED -> SyncOutcome(
                pushed = pushed,
                failed = failed,
                remaining = db.pendingCount(),
                authExpired = true,
                error = "Session expired. Please sign in again.",
            )
            NETWORK_UNREACHABLE -> SyncOutcome(
                pushed = pushed,
                failed = failed,
                remaining = db.pendingCount(),
                networkError = true,
            )
            else -> SyncOutcome(
                pushed = pushed,
                failed = failed,
                remaining = db.pendingCount(),
                error = pullError,
            )
        }
    }

    /** Refresh every read endpoint into the cache. Returns an error message or null. */
    suspend fun refresh(): String? = withContext(Dispatchers.IO) {
        if (!tokenStore.isSignedIn) {
            null
        } else {
            when (val result = refreshAllLocked()) {
                NETWORK_UNREACHABLE -> "No connection to the server."
                else -> result
            }
        }
    }

    private fun refreshAllLocked(): String? {
        var error: String? = null
        for ((key, path) in READ_ENDPOINTS) {
            try {
                val data = api.get(path) ?: continue
                if (key == KEY_ACCOUNT) {
                    val user = data.optJSONObject("user") ?: continue
                    db.putCache(KEY_ACCOUNT, user.toString())
                    runCatching { tokenStore.saveAccount(Account.fromJson(user)) }
                } else {
                    db.putCache(key, data.toString())
                }
            } catch (apiError: ApiException) {
                if (apiError.status == 401) {
                    tokenStore.clear()
                    return AUTH_EXPIRED
                }
                if (error == null) error = apiError.message
            } catch (networkError: NetworkException) {
                break
            }
        }
        return error
    }

    // ---- Outbox helpers -------------------------------------------------

    suspend fun enqueueCreateAnimal(
        tagId: String,
        name: String,
        species: String,
        gender: String,
        breed: String?,
        buyingPrice: Double,
        dob: String?,
        quantity: Int,
    ) = enqueue(
        method = "POST",
        path = "/animals",
        body = JSONObject()
            .put("tag_id", tagId)
            .put("name", name)
            .put("species", species)
            .put("gender", gender)
            .put("buying_price", buyingPrice)
            .put("quantity", quantity)
            .apply {
                if (!breed.isNullOrBlank()) put("breed", breed)
                if (!dob.isNullOrBlank()) put("dob", dob)
            },
        kind = "animal.create",
        summary = "Add animal $tagId",
    )

    suspend fun enqueueAnimalStatus(animal: Animal, status: String) = enqueue(
        method = "POST",
        path = "/animals/${animal.id}/status",
        body = JSONObject().put("status", status),
        kind = "animal.status",
        summary = "${animal.tagId} → $status",
    )

    suspend fun enqueueAnimalSale(
        animal: Animal,
        quantity: Int,
        salePrice: Double,
        customerName: String?,
    ) = enqueue(
        method = "POST",
        path = "/animals/${animal.id}/sale",
        body = JSONObject()
            .put("quantity", quantity)
            .put("sale_price", salePrice)
            .put("customer_name", customerName?.takeIf { it.isNotBlank() } ?: "Walk-in"),
        kind = "animal.sale",
        summary = "Sell ${animal.tagId} ×$quantity",
    )

    suspend fun enqueueCreateStock(
        name: String,
        unit: String,
        category: String,
        quantity: Double,
        unitCost: Double,
        minThreshold: Int,
    ) = enqueue(
        method = "POST",
        path = "/stock",
        body = JSONObject()
            .put("name", name)
            .put("unit", unit)
            .put("category", category)
            .put("quantity", quantity)
            .put("unit_cost", unitCost)
            .put("min_threshold", minThreshold),
        kind = "stock.create",
        summary = "Add stock $name",
    )

    suspend fun enqueueRestock(
        item: StockItem,
        quantity: Double,
        sourceType: String,
        unitCost: Double,
    ) = enqueue(
        method = "POST",
        path = "/stock/${item.id}/restock",
        body = JSONObject()
            .put("quantity", quantity)
            .put("source_type", sourceType)
            .put("unit_cost", unitCost),
        kind = "stock.restock",
        summary = "Restock ${item.name} +$quantity",
    )

    suspend fun enqueueStockUse(item: StockItem, quantity: Double) = enqueue(
        method = "POST",
        path = "/stock/${item.id}/use",
        body = JSONObject().put("quantity", quantity),
        kind = "stock.use",
        summary = "Use ${item.name} -$quantity",
    )

    suspend fun enqueueCreateProduce(
        name: String,
        unit: String,
        category: String,
        minThreshold: Int,
    ) = enqueue(
        method = "POST",
        path = "/produce",
        body = JSONObject()
            .put("name", name)
            .put("unit", unit)
            .put("category", category)
            .put("min_threshold", minThreshold),
        kind = "produce.create",
        summary = "Add produce $name",
    )

    suspend fun enqueueHarvest(item: ProduceItem, quantity: Double) = enqueue(
        method = "POST",
        path = "/produce/${item.id}/harvest",
        body = JSONObject().put("quantity", quantity),
        kind = "produce.harvest",
        summary = "Harvest ${item.name} +$quantity",
    )

    suspend fun enqueueProduceSale(
        item: ProduceItem,
        quantity: Double,
        price: Double,
        customerName: String?,
    ) = enqueue(
        method = "POST",
        path = "/produce/${item.id}/sell",
        body = JSONObject()
            .put("quantity", quantity)
            .put("price", price)
            .put("customer_name", customerName?.takeIf { it.isNotBlank() } ?: "Walk-in"),
        kind = "produce.sale",
        summary = "Sell ${item.name} ×$quantity",
    )

    suspend fun retryFailed() = withContext(Dispatchers.IO) { db.retryFailed() }
    suspend fun discard(id: Long) = withContext(Dispatchers.IO) { db.delete(id) }
    suspend fun clearOutbox() = withContext(Dispatchers.IO) { db.clearOutbox() }

    private suspend fun enqueue(
        method: String,
        path: String,
        body: JSONObject,
        kind: String,
        summary: String,
    ): Long = withContext(Dispatchers.IO) {
        val key = "and-" + UUID.randomUUID().toString().replace("-", "")
        db.enqueue(key, method, path, body.toString(), kind, summary)
    }

    private fun cachedObject(key: String): JSONObject? =
        db.getCache(key)?.let { raw -> runCatching { JSONObject(raw) }.getOrNull() }

    private fun Account.toJson(): JSONObject = JSONObject()
        .put("id", id)
        .put("username", username)
        .put("email", email)
        .put("role", role)
        .put("status", status)

    private companion object {
        const val KEY_ACCOUNT = "account"
        const val KEY_OVERVIEW = "overview"
        const val KEY_ALERTS = "alerts"
        const val KEY_ANIMALS = "animals"
        const val KEY_STOCK = "stock"
        const val KEY_PRODUCE = "produce"
        const val KEY_SALES = "sales"
        const val KEY_SETTINGS = "settings"
        const val KEY_REPORT = "report"
        const val AUTH_EXPIRED = "__auth_expired__"
        const val NETWORK_UNREACHABLE = "__network_unreachable__"

        val READ_ENDPOINTS = listOf(
            KEY_ACCOUNT to "/auth/me",
            KEY_OVERVIEW to "/overview",
            KEY_ALERTS to "/alerts",
            KEY_ANIMALS to "/animals?limit=500",
            KEY_STOCK to "/stock?limit=500",
            KEY_PRODUCE to "/produce?limit=500",
            KEY_SALES to "/sales?limit=200",
            KEY_SETTINGS to "/settings",
            KEY_REPORT to "/reports/summary",
        )

        val PERMANENT_FAILURES = setOf(400, 403, 404, 409, 422)
    }
}
