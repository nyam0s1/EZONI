package com.nyam0s1.ezoni.data.remote

import okhttp3.mockwebserver.MockResponse
import okhttp3.mockwebserver.MockWebServer
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

class EzoniApiTest {

    private lateinit var server: MockWebServer
    private var token: String? = null
    private lateinit var api: EzoniApi

    @Before
    fun setUp() {
        server = MockWebServer()
        server.start()
        token = null
        api = EzoniApi(server.url("/api/v1").toString()) { token }
    }

    @After
    fun tearDown() {
        server.shutdown()
    }

    private fun jsonResponse(status: Int, body: String): MockResponse =
        MockResponse().setResponseCode(status).setHeader("Content-Type", "application/json").setBody(body)

    @Test
    fun `login posts credentials and returns token and account`() {
        server.enqueue(
            jsonResponse(
                200,
                """
                {
                  "ok": true,
                  "data": {
                    "token": "ez1_abc123",
                    "token_type": "Bearer",
                    "expires_at": "2027-03-21T13:14:48+03:00",
                    "user": { "id": 2, "username": "farmer", "email": "farmer@example.com",
                              "role": "user", "status": "active" }
                  }
                }
                """.trimIndent(),
            ),
        )

        val result = api.login("farmer", "secret", "Pixel 8")

        assertEquals("ez1_abc123", result.token)
        assertEquals("2027-03-21T13:14:48+03:00", result.expiresAt)
        assertEquals("farmer", result.account?.username)
        assertEquals(2, result.account?.id)

        val request = server.takeRequest()
        assertEquals("POST", request.method)
        assertEquals("/api/v1/auth/login", request.path)
        assertTrue(request.getHeader("Content-Type")!!.startsWith("application/json"))
        val body = JSONObject(request.body.readUtf8())
        assertEquals("farmer", body.getString("username"))
        assertEquals("secret", body.getString("password"))
        assertEquals("Pixel 8", body.getString("device_name"))
        assertNull(request.getHeader("Authorization"))
    }

    @Test
    fun `protected calls send bearer token and return data object`() {
        token = "ez1_live_token"
        server.enqueue(
            jsonResponse(
                200,
                """{ "ok": true, "data": { "status": "ok", "version": "v1" } }""",
            ),
        )

        val data = api.get("/health")

        assertNotNull(data)
        assertEquals("ok", data!!.optString("status"))
        val request = server.takeRequest()
        assertEquals("GET", request.method)
        assertEquals("/api/v1/health", request.path)
        assertEquals("Bearer ez1_live_token", request.getHeader("Authorization"))
    }

    @Test
    fun `error envelope maps status code message and fields`() {
        server.enqueue(
            jsonResponse(
                422,
                """
                {
                  "ok": false,
                  "error": {
                    "code": "validation_failed",
                    "message": "Quantity is required.",
                    "fields": { "quantity": "Quantity is required." }
                  }
                }
                """.trimIndent(),
            ),
        )

        val error = runCatching { api.send("POST", "/stock", JSONObject(), null) }.exceptionOrNull()

        assertTrue(error is ApiException)
        val apiError = error as ApiException
        assertEquals(422, apiError.status)
        assertEquals("validation_failed", apiError.code)
        assertEquals("Quantity is required.", apiError.message)
        assertEquals("Quantity is required.", apiError.fields["quantity"])
    }

    @Test
    fun `sends idempotency key only when provided`() {
        server.enqueue(jsonResponse(201, """{ "ok": true, "data": { "item": { "id": 1 } } }"""))
        server.enqueue(jsonResponse(201, """{ "ok": true, "data": { "item": { "id": 2 } } }"""))
        token = "ez1_token"

        api.send("POST", "/stock", JSONObject().put("name", "Feed"), "and-0123456789abcdef")
        api.send("POST", "/stock", JSONObject().put("name", "Feed"), null)

        val withKey = server.takeRequest()
        assertEquals("and-0123456789abcdef", withKey.getHeader("Idempotency-Key"))
        val withoutKey = server.takeRequest()
        assertNull(withoutKey.getHeader("Idempotency-Key"))
    }

    @Test
    fun `sendStored sends the stored body verbatim so retries hash identically`() {
        server.enqueue(jsonResponse(201, """{ "ok": true, "data": { "item": { "id": 1 } } }"""))
        token = "ez1_token"
        val stored = """{"quantity":4,"note":"a  b"}"""

        api.sendStored("POST", "/stock/1/use", stored, "and-fixed-key-123456")

        val request = server.takeRequest()
        assertEquals(stored, request.body.readUtf8())
        assertEquals("and-fixed-key-123456", request.getHeader("Idempotency-Key"))
    }

    @Test
    fun `204 no content returns null`() {
        server.enqueue(MockResponse().setResponseCode(204))
        token = "ez1_token"

        assertNull(api.send("POST", "/auth/logout", JSONObject(), null))
        assertEquals("POST", server.takeRequest().method)
    }

    @Test
    fun `non json error becomes invalid_response`() {
        server.enqueue(MockResponse().setResponseCode(502).setBody("<html>Bad Gateway</html>"))

        val error = runCatching { api.get("/health") }.exceptionOrNull()

        assertTrue(error is ApiException)
        assertEquals(502, (error as ApiException).status)
        assertEquals("invalid_response", error.code)
    }

    @Test
    fun `unreachable server raises NetworkException`() {
        server.shutdown()

        val error = runCatching { api.get("/health") }.exceptionOrNull()

        assertTrue(error is NetworkException)
    }
}
