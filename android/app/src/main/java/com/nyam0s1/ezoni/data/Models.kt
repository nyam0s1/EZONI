package com.nyam0s1.ezoni.data

import org.json.JSONArray
import org.json.JSONObject

/** A signed-in account as returned by `/auth/login`, `/auth/me` and `/profile`. */
data class Account(
    val id: Int,
    val username: String,
    val email: String,
    val role: String,
    val status: String,
) {
    val isAdmin: Boolean get() = role.equals("admin", ignoreCase = true)

    companion object {
        fun fromJson(json: JSONObject): Account = Account(
            id = json.optInt("id"),
            username = json.optString("username"),
            email = json.optString("email"),
            role = json.optString("role", "user"),
            status = json.optString("status", "active"),
        )
    }
}

data class Animal(
    val id: Int,
    val tagId: String,
    val name: String,
    val species: String,
    val gender: String,
    val breed: String?,
    val buyingPrice: Double,
    val dob: String?,
    val quantity: Int,
    val status: String,
) {
    companion object {
        fun fromJson(json: JSONObject): Animal = Animal(
            id = json.optInt("id"),
            tagId = json.optString("tag_id"),
            name = json.optString("name"),
            species = json.optString("species"),
            gender = json.optString("gender"),
            breed = json.optNullableString("breed"),
            buyingPrice = json.optDouble("buying_price", 0.0),
            dob = json.optNullableString("dob"),
            quantity = json.optInt("quantity", 0),
            status = json.optString("status"),
        )
    }
}

data class StockItem(
    val id: Int,
    val name: String,
    val quantity: Double,
    val unit: String,
    val category: String,
    val minThreshold: Double,
    val isLow: Boolean,
) {
    companion object {
        fun fromJson(json: JSONObject): StockItem = StockItem(
            id = json.optInt("id"),
            name = json.optString("name"),
            quantity = json.optDouble("quantity", 0.0),
            unit = json.optString("unit"),
            category = json.optString("category"),
            minThreshold = json.optDouble("min_threshold", 0.0),
            isLow = json.optBoolean("is_low"),
        )
    }
}

data class ProduceItem(
    val id: Int,
    val name: String,
    val quantity: Double,
    val unit: String,
    val category: String,
    val minThreshold: Double,
    val isLow: Boolean,
) {
    companion object {
        fun fromJson(json: JSONObject): ProduceItem = ProduceItem(
            id = json.optInt("id"),
            name = json.optString("name"),
            quantity = json.optDouble("quantity", 0.0),
            unit = json.optString("unit"),
            category = json.optString("category"),
            minThreshold = json.optDouble("min_threshold", 0.0),
            isLow = json.optBoolean("is_low"),
        )
    }
}

data class LedgerRow(
    val id: Int,
    val productName: String,
    val actionType: String,
    val quantity: Double,
    val unit: String,
    val unitPrice: Double,
    val totalRevenue: Double,
    val customerName: String?,
    val performedBy: String,
    val logDate: String,
) {
    companion object {
        fun fromJson(json: JSONObject): LedgerRow = LedgerRow(
            id = json.optInt("id"),
            productName = json.optString("product_name"),
            actionType = json.optString("action_type"),
            quantity = json.optDouble("quantity", 0.0),
            unit = json.optString("unit"),
            unitPrice = json.optDouble("unit_price", 0.0),
            totalRevenue = json.optDouble("total_revenue", 0.0),
            customerName = json.optNullableString("customer_name"),
            performedBy = json.optString("performed_by"),
            logDate = json.optString("log_date"),
        )
    }
}

data class AlertItem(
    val id: Int?,
    val name: String,
    val category: String,
    val quantity: Double,
    val unit: String,
    val minThreshold: Double,
    val type: String,
) {
    companion object {
        fun fromJson(json: JSONObject): AlertItem = AlertItem(
            id = if (json.isNull("id")) null else json.optInt("id"),
            name = json.optString("name"),
            category = json.optString("category"),
            quantity = json.optDouble("quantity", 0.0),
            unit = json.optString("unit"),
            minThreshold = json.optDouble("min_threshold", 0.0),
            type = json.optString("type"),
        )
    }
}

data class Alerts(
    val stock: List<AlertItem> = emptyList(),
    val produce: List<AlertItem> = emptyList(),
    val livestock: List<AlertItem> = emptyList(),
) {
    val total: Int get() = stock.size + produce.size + livestock.size

    companion object {
        fun fromJson(json: JSONObject): Alerts = Alerts(
            stock = json.optJSONArray("stock").toObjectList(AlertItem::fromJson),
            produce = json.optJSONArray("produce").toObjectList(AlertItem::fromJson),
            livestock = json.optJSONArray("livestock").toObjectList(AlertItem::fromJson),
        )
    }
}

data class Overview(
    val date: String,
    val revenueToday: Double,
    val productionToday: Double,
    val activeAnimals: Int,
    val totalUsers: Int,
    val pendingUsers: Int,
    val stockAlerts: Int,
    val produceAlerts: Int,
    val livestockAlerts: Int,
    val recent: List<LedgerRow>,
) {
    val totalAlerts: Int get() = stockAlerts + produceAlerts + livestockAlerts

    companion object {
        fun fromJson(json: JSONObject): Overview {
            val metrics = json.optJSONObject("metrics") ?: JSONObject()
            val alerts = metrics.optJSONObject("alerts") ?: JSONObject()
            return Overview(
                date = json.optString("date"),
                revenueToday = metrics.optDouble("revenue_today", 0.0),
                productionToday = metrics.optDouble("production_today", 0.0),
                activeAnimals = metrics.optInt("active_animals"),
                totalUsers = metrics.optInt("total_users"),
                pendingUsers = metrics.optInt("pending_users"),
                stockAlerts = alerts.optInt("stock"),
                produceAlerts = alerts.optInt("produce"),
                livestockAlerts = alerts.optInt("livestock"),
                recent = json.optJSONArray("recent_activity").toObjectList(LedgerRow::fromJson),
            )
        }
    }
}

data class Species(val name: String, val minThreshold: Int) {
    companion object {
        fun fromJson(json: JSONObject): Species = Species(
            name = json.optString("name"),
            minThreshold = json.optInt("min_threshold", 0),
        )
    }
}

data class CategoryOption(val id: Int, val value: String) {
    companion object {
        fun fromJson(json: JSONObject): CategoryOption = CategoryOption(
            id = json.optInt("id"),
            value = json.optString("value"),
        )
    }
}

data class Settings(
    val species: List<Species>,
    val stockCategories: List<CategoryOption>,
    val produceCategories: List<CategoryOption>,
    val units: List<String>,
) {
    companion object {
        fun fromJson(json: JSONObject): Settings = Settings(
            species = json.optJSONArray("species").toObjectList(Species::fromJson),
            stockCategories = json.optJSONArray("stock_categories").toObjectList(CategoryOption::fromJson),
            produceCategories = json.optJSONArray("produce_categories").toObjectList(CategoryOption::fromJson),
            units = json.optJSONArray("units").toStringList(),
        )
    }
}

data class ChartPoint(val date: String, val income: Double)

data class ReportSummary(
    val start: String,
    val end: String,
    val income: Double,
    val expenses: Double,
    val netProfit: Double,
    val productionUnits: Double,
    val chart: List<ChartPoint>,
) {
    companion object {
        fun fromJson(json: JSONObject): ReportSummary = ReportSummary(
            start = json.optString("start"),
            end = json.optString("end"),
            income = json.optDouble("income", 0.0),
            expenses = json.optDouble("expenses", 0.0),
            netProfit = json.optDouble("net_profit", 0.0),
            productionUnits = json.optDouble("production_units", 0.0),
            chart = json.optJSONArray("chart").toObjectList { point ->
                ChartPoint(point.optString("date"), point.optDouble("income", 0.0))
            },
        )
    }
}

/** Everything the app can show offline, assembled from cached JSON snapshots. */
data class FarmSnapshot(
    val account: Account? = null,
    val overview: Overview? = null,
    val alerts: Alerts = Alerts(),
    val animals: List<Animal> = emptyList(),
    val stock: List<StockItem> = emptyList(),
    val produce: List<ProduceItem> = emptyList(),
    val sales: List<LedgerRow> = emptyList(),
    val settings: Settings? = null,
    val report: ReportSummary? = null,
    val cachedAt: Long = 0L,
) {
    val isEmpty: Boolean
        get() = overview == null && animals.isEmpty() && stock.isEmpty() && produce.isEmpty()
}

/** A queued offline mutation waiting to be pushed to the server. */
data class PendingMutation(
    val id: Long,
    val idempotencyKey: String,
    val method: String,
    val path: String,
    val body: String,
    val kind: String,
    val summary: String,
    val createdAt: Long,
    val attempts: Int,
    val lastError: String?,
    val failed: Boolean,
) {
    val displayTime: String
        get() = java.text.SimpleDateFormat("dd MMM HH:mm", java.util.Locale.getDefault())
            .format(java.util.Date(createdAt))
}

// ---- JSON helpers -------------------------------------------------------

internal fun JSONObject.optNullableString(key: String): String? =
    if (isNull(key)) null else optString(key).takeIf { it.isNotEmpty() }

internal fun <T> JSONArray?.toObjectList(transform: (JSONObject) -> T): List<T> {
    if (this == null) return emptyList()
    val items = ArrayList<T>(length())
    for (index in 0 until length()) {
        val value = optJSONObject(index)
        if (value != null) items.add(transform(value))
    }
    return items
}

internal fun JSONArray?.toStringList(): List<String> {
    if (this == null) return emptyList()
    val items = ArrayList<String>(length())
    for (index in 0 until length()) {
        val value = optString(index)
        if (value.isNotEmpty()) items.add(value)
    }
    return items
}
