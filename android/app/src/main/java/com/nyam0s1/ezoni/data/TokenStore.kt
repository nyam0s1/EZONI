package com.nyam0s1.ezoni.data

import android.content.Context

/**
 * Stores the device's bearer token and last known account.
 *
 * The token is kept in the app's private SharedPreferences (the app has
 * `allowBackup="false"`, so it is never copied off the device). It is only
 * written after a successful sign-in and cleared on sign-out or a `401`.
 */
class TokenStore(context: Context) {
    private val prefs = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)

    val token: String?
        get() = prefs.getString(KEY_TOKEN, null)

    val expiresAt: String?
        get() = prefs.getString(KEY_EXPIRES, null)

    val isSignedIn: Boolean
        get() = !token.isNullOrBlank()

    fun save(token: String, expiresAt: String?, account: Account?) {
        prefs.edit()
            .putString(KEY_TOKEN, token)
            .putString(KEY_EXPIRES, expiresAt)
            .putString(KEY_ACCOUNT, account?.toJsonString())
            .apply()
    }

    fun saveAccount(account: Account) {
        prefs.edit().putString(KEY_ACCOUNT, account.toJsonString()).apply()
    }

    fun account(): Account? = prefs.getString(KEY_ACCOUNT, null)?.let { raw ->
        runCatching { Account.fromJson(org.json.JSONObject(raw)) }.getOrNull()
    }

    fun clear() {
        prefs.edit().remove(KEY_TOKEN).remove(KEY_EXPIRES).remove(KEY_ACCOUNT).apply()
    }

    private fun Account.toJsonString(): String = org.json.JSONObject()
        .put("id", id)
        .put("username", username)
        .put("email", email)
        .put("role", role)
        .put("status", status)
        .toString()

    private companion object {
        const val PREFS_NAME = "ezoni_auth"
        const val KEY_TOKEN = "token"
        const val KEY_EXPIRES = "expires_at"
        const val KEY_ACCOUNT = "account"
    }
}
