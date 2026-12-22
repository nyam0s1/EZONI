package com.nyam0s1.ezoni.data.remote

import com.nyam0s1.ezoni.data.Account
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody.Companion.toRequestBody
import org.json.JSONArray
import org.json.JSONObject
import java.io.IOException
import java.util.concurrent.TimeUnit

/** The server answered with a structured `{ ok: false, error: ... }` envelope. */
class ApiException(
    val status: Int,
    val code: String,
    override val message: String,
    val fields: Map<String, String> = emptyMap(),
) : Exception(message)

/** The request never reached the server (offline, timeout, DNS, TLS, ...). */
class NetworkException(message: String, cause: Throwable? = null) : Exception(message, cause)

data class LoginResult(
    val token: String,
    val expiresAt: String?,
    val account: Account?,
)

/**
 * Thin, stateless client for the EZONI `/api/v1` JSON API.
 *
 * Every call returns the `data` object of the response envelope. Errors are
 * raised as [ApiException] (so callers can match on `error.code`) or
 * [NetworkException] (so the sync layer can retry later).
 */
class EzoniApi(
    baseUrl: String,
    private val tokenProvider: () -> String?,
) {
    private val root = baseUrl.trimEnd('/')
    private val client = OkHttpClient.Builder()
        .connectTimeout(20, TimeUnit.SECONDS)
        .readTimeout(40, TimeUnit.SECONDS)
        .writeTimeout(40, TimeUnit.SECONDS)
        .retryOnConnectionFailure(true)
        .build()
    private val jsonMedia = "application/json; charset=utf-8".toMediaType()

    fun login(username: String, password: String, deviceName: String): LoginResult {
        val body = JSONObject()
            .put("username", username)
            .put("password", password)
            .put("device_name", deviceName)
        val data = send("POST", "/auth/login", body, idempotencyKey = null) ?: JSONObject()
        return LoginResult(
            token = data.optString("token"),
            expiresAt = data.optNullable("expires_at"),
            account = data.optJSONObject("user")?.let(Account::fromJson),
        )
    }

    fun me(): Account? =
        send("GET", "/auth/me", null, null)?.optJSONObject("user")?.let(Account::fromJson)

    fun logout() {
        send("POST", "/auth/logout", JSONObject(), null)
    }

    fun get(path: String): JSONObject? = send("GET", path, null, null)

    fun send(
        method: String,
        path: String,
        body: JSONObject?,
        idempotencyKey: String?,
    ): JSONObject? = sendText(method, path, body?.toString(), idempotencyKey)

    /**
     * Send a body that was stored earlier (for example an outbox row) byte for
     * byte, so a retry hashes to the same request on the server.
     */
    fun sendStored(
        method: String,
        path: String,
        bodyText: String,
        idempotencyKey: String?,
    ): JSONObject? = sendText(method, path, bodyText, idempotencyKey)

    private fun sendText(
        method: String,
        path: String,
        bodyText: String?,
        idempotencyKey: String?,
    ): JSONObject? {
        val builder = Request.Builder()
            .url(root + normalize(path))
            .header("Accept", "application/json")
        val token = tokenProvider()
        if (!token.isNullOrBlank()) {
            builder.header("Authorization", "Bearer $token")
        }
        if (idempotencyKey != null) {
            builder.header("Idempotency-Key", idempotencyKey)
        }

        val requestBody = when {
            bodyText != null -> bodyText.toRequestBody(jsonMedia)
            method == "POST" || method == "PATCH" || method == "PUT" -> "{}".toRequestBody(jsonMedia)
            else -> null
        }
        builder.method(method.uppercase(), requestBody)

        val response = try {
            client.newCall(builder.build()).execute()
        } catch (error: IOException) {
            throw NetworkException("No connection to the server. Check your internet and try again.", error)
        }

        response.use {
            val text = it.body?.string().orEmpty()
            val status = it.code
            if (status == 204) return null

            val payload = runCatching { JSONObject(text) }.getOrElse {
                if (status in 200..299) return null
                throw ApiException(status, "invalid_response", "The server returned an unexpected response.")
            }

            if (status in 200..299 && payload.optBoolean("ok", false)) {
                return payload.toDataObject()
            }

            val error = payload.optJSONObject("error")
            throw ApiException(
                status = status,
                code = error?.optString("code").orEmpty().ifEmpty { "http_$status" },
                message = error?.optString("message").orEmpty().ifEmpty { "Request failed ($status)." },
                fields = error?.optJSONObject("fields").toStringMap(),
            )
        }
    }

    private fun JSONObject.toDataObject(): JSONObject? = when (val data = opt("data")) {
        null, JSONObject.NULL -> null
        is JSONObject -> data
        is JSONArray -> JSONObject().put("items", data)
        else -> JSONObject().put("value", data)
    }

    private fun JSONObject?.toStringMap(): Map<String, String> {
        if (this == null) return emptyMap()
        val map = LinkedHashMap<String, String>()
        keys().forEach { key -> map[key] = optString(key) }
        return map
    }

    private fun JSONObject.optNullable(key: String): String? =
        if (isNull(key)) null else optString(key).takeIf { it.isNotEmpty() }

    private fun normalize(path: String): String = if (path.startsWith("/")) path else "/$path"
}
