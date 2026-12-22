package com.nyam0s1.ezoni.data

import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class ModelsTest {

    @Test
    fun `parses overview with metrics alerts and recent activity`() {
        val overview = Overview.fromJson(
            JSONObject(
                """
                {
                  "date": "2026-12-21",
                  "metrics": {
                    "revenue_today": 270080.0,
                    "production_today": 12.0,
                    "active_animals": 3,
                    "total_users": 4,
                    "pending_users": 1,
                    "alerts": { "total": 5, "stock": 1, "produce": 1, "livestock": 3 }
                  },
                  "recent_activity": [
                    { "id": 5, "product_name": "Kale", "action_type": "Sold", "quantity": 5.0,
                      "unit": "bunch", "unit_price": 20.0, "total_revenue": 100.0,
                      "customer_name": "Walk-in", "performed_by": "farmer",
                      "log_date": "2026-12-21T13:20:00+03:00", "produce_id": 1 }
                  ]
                }
                """.trimIndent(),
            ),
        )

        assertEquals("2026-12-21", overview.date)
        assertEquals(270080.0, overview.revenueToday, 0.001)
        assertEquals(12.0, overview.productionToday, 0.001)
        assertEquals(3, overview.activeAnimals)
        assertEquals(1, overview.stockAlerts)
        assertEquals(3, overview.livestockAlerts)
        assertEquals(5, overview.totalAlerts)
        assertEquals(1, overview.recent.size)
        assertEquals("Kale", overview.recent[0].productName)
        assertEquals("Sold", overview.recent[0].actionType)
        assertEquals(100.0, overview.recent[0].totalRevenue, 0.001)
        assertEquals("Walk-in", overview.recent[0].customerName)
    }

    @Test
    fun `parses alerts including livestock rows with null id`() {
        val alerts = Alerts.fromJson(
            JSONObject(
                """
                {
                  "stock":   [{ "id": 1, "name": "Mineral Salt", "category": "Meds", "quantity": 2.0, "unit": "kg", "min_threshold": 5.0, "type": "stock" }],
                  "produce": [{ "id": 2, "name": "Kale", "category": "Crops", "quantity": 3.0, "unit": "bunch", "min_threshold": 5.0, "type": "produce" }],
                  "livestock": [{ "id": null, "name": "Cattle", "category": "Livestock", "quantity": 0.0, "unit": "Heads", "min_threshold": 5.0, "type": "livestock" }],
                  "total": 3
                }
                """.trimIndent(),
            ),
        )

        assertEquals(3, alerts.total)
        assertEquals("Mineral Salt", alerts.stock[0].name)
        assertEquals(1, alerts.stock[0].id)
        assertNull(alerts.livestock[0].id)
        assertEquals("Livestock", alerts.livestock[0].category)
        assertEquals(5.0, alerts.livestock[0].minThreshold, 0.001)
    }

    @Test
    fun `parses lists nested inside items`() {
        val data = JSONObject(
            """
            {
              "items": [
                { "id": 1, "tag_id": "COW-001", "name": "Bessie", "species": "Cattle", "gender": "Female",
                  "breed": "Friesian", "buying_price": 50000.0, "dob": "2024-01-15", "mother_id": null,
                  "quantity": 3, "status": "Active", "created_at": "2026-12-21T13:15:00+03:00" }
              ],
              "total": 1, "limit": 500, "offset": 0
            }
            """.trimIndent(),
        )
        val animals = data.optJSONArray("items").toObjectList(Animal::fromJson)
        assertEquals(1, animals.size)
        val animal = animals[0]
        assertEquals("COW-001", animal.tagId)
        assertEquals("Bessie", animal.name)
        assertEquals(50000.0, animal.buyingPrice, 0.001)
        assertEquals(3, animal.quantity)
        assertEquals("Friesian", animal.breed)
        assertFalse(animal.status == "Sold")
    }

    @Test
    fun `parses stock and produce flags`() {
        val stock = StockItem.fromJson(
            JSONObject("""{ "id": 1, "name": "Dairy Meal", "quantity": 20.0, "unit": "kg", "category": "Feeds", "min_threshold": 10.0, "is_low": false, "created_at": "2026-12-21T13:15:00+03:00" }"""),
        )
        assertEquals(20.0, stock.quantity, 0.001)
        assertFalse(stock.isLow)
        assertEquals("kg", stock.unit)

        val produce = ProduceItem.fromJson(
            JSONObject("""{ "id": 2, "name": "Kale", "quantity": 3.0, "unit": "bunch", "category": "Crops", "min_threshold": 5.0, "is_low": true, "created_at": "2026-12-21T13:15:00+03:00" }"""),
        )
        assertTrue(produce.isLow)
        assertEquals(5.0, produce.minThreshold, 0.001)
    }

    @Test
    fun `parses settings pickers`() {
        val settings = Settings.fromJson(
            JSONObject(
                """
                {
                  "species": [ { "name": "Cattle", "min_threshold": 5 } ],
                  "stock_categories": [ { "id": 1, "value": "Feeds" } ],
                  "produce_categories": [ { "id": 4, "value": "Dairy" } ],
                  "units": ["bags", "kg"]
                }
                """.trimIndent(),
            ),
        )
        assertEquals("Cattle", settings.species[0].name)
        assertEquals(5, settings.species[0].minThreshold)
        assertEquals("Feeds", settings.stockCategories[0].value)
        assertEquals("Dairy", settings.produceCategories[0].value)
        assertEquals(listOf("bags", "kg"), settings.units)
    }

    @Test
    fun `parses report summary and chart`() {
        val report = ReportSummary.fromJson(
            JSONObject(
                """
                {
                  "start": "2026-12-21", "end": "2026-12-21",
                  "income": 270080.0, "expenses": 600.0, "net_profit": 269480.0,
                  "production_units": 12.0,
                  "chart": [ { "date": "2026-12-21", "income": 270080.0 } ]
                }
                """.trimIndent(),
            ),
        )
        assertEquals(270080.0, report.income, 0.001)
        assertEquals(600.0, report.expenses, 0.001)
        assertEquals(269480.0, report.netProfit, 0.001)
        assertEquals(1, report.chart.size)
        assertEquals(270080.0, report.chart[0].income, 0.001)
    }

    @Test
    fun `parses account shape`() {
        val account = Account.fromJson(
            JSONObject("""{ "id": 2, "username": "farmer", "email": "farmer@example.com", "role": "user", "status": "active" }"""),
        )
        assertEquals(2, account.id)
        assertEquals("farmer", account.username)
        assertFalse(account.isAdmin)
    }
}
