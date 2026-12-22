package com.nyam0s1.ezoni.data

import android.content.Context
import android.net.ConnectivityManager
import android.net.Network
import android.net.NetworkCapabilities
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.withContext
import kotlinx.coroutines.sync.withLock

data class SyncState(
    val online: Boolean = true,
    val syncing: Boolean = false,
    val pending: Int = 0,
    val failed: Int = 0,
    val lastSyncedAt: Long = 0L,
    val error: String? = null,
)

/**
 * Application-scoped coordinator between the UI, the cache and the sync engine.
 *
 * It survives activity recreation, keeps the UI's snapshot current, watches the
 * network, and serialises sync runs so two triggers cannot push at once.
 */
class FarmStore(context: Context) {
    private val appContext = context.applicationContext
    val repository = FarmRepository(appContext)
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.Main.immediate)
    private val syncMutex = Mutex()

    private val _snapshot = MutableStateFlow(repository.snapshot())
    val snapshot: StateFlow<FarmSnapshot> = _snapshot.asStateFlow()

    private val _syncState = MutableStateFlow(
        SyncState(
            online = isOnline(),
            pending = repository.pendingCount(),
            failed = repository.failedCount(),
        ),
    )
    val syncState: StateFlow<SyncState> = _syncState.asStateFlow()

    private val connectivityManager =
        appContext.getSystemService(ConnectivityManager::class.java)

    private val networkCallback = object : ConnectivityManager.NetworkCallback() {
        override fun onAvailable(network: Network) {
            _syncState.update { it.copy(online = true) }
            if (repository.isSignedIn()) syncNow()
        }

        override fun onLost(network: Network) {
            _syncState.update { it.copy(online = isOnline()) }
        }

        override fun onCapabilitiesChanged(
            network: Network,
            capabilities: NetworkCapabilities,
        ) {
            _syncState.update { it.copy(online = capabilities.hasInternetCapability()) }
        }
    }

    init {
        runCatching { connectivityManager?.registerDefaultNetworkCallback(networkCallback) }
        refreshSnapshot()
    }

    fun start() {
        refreshSnapshot()
        if (repository.isSignedIn()) syncNow()
    }

    fun refreshSnapshot() {
        scope.launch { reloadSnapshot() }
    }

    /** Read the cache on the IO dispatcher and publish it to the UI. */
    private suspend fun reloadSnapshot() {
        val (snapshot, pendingCount, failedCount) = withContext(Dispatchers.IO) {
            Triple(repository.snapshot(), repository.pendingCount(), repository.failedCount())
        }
        _snapshot.value = snapshot
        _syncState.update { it.copy(pending = pendingCount, failed = failedCount) }
    }

    fun pending(): List<PendingMutation> = repository.pending()

    suspend fun signIn(username: String, password: String): Result<Account> = runCatching {
        val account = repository.login(username, password)
        performSync()
        account
    }

    suspend fun signOut() {
        runCatching { repository.logout() }
        _snapshot.value = FarmSnapshot()
        _syncState.value = SyncState(online = isOnline())
    }

    /** Queue a mutation, then push it and refresh the cache if the network allows. */
    suspend fun mutate(block: suspend FarmRepository.() -> Unit) {
        try {
            repository.block()
        } catch (error: Exception) {
            _syncState.update { it.copy(error = error.message) }
            return
        }
        performSync()
    }

    fun syncNow() {
        scope.launch { performSync() }
    }

    fun retryFailed() {
        scope.launch {
            repository.retryFailed()
            reloadSnapshot()
            performSync()
        }
    }

    fun discard(id: Long) {
        scope.launch {
            repository.discard(id)
            reloadSnapshot()
        }
    }

    fun clearOutbox() {
        scope.launch {
            repository.clearOutbox()
            reloadSnapshot()
        }
    }

    private suspend fun performSync() {
        if (!repository.isSignedIn()) {
            reloadSnapshot()
            return
        }
        syncMutex.withLock {
            _syncState.update { it.copy(syncing = true, error = null) }
            val outcome = repository.sync()
            reloadSnapshot()
            _syncState.update {
                it.copy(
                    syncing = false,
                    pending = outcome.remaining,
                    lastSyncedAt = if (outcome.ok) System.currentTimeMillis() else it.lastSyncedAt,
                    error = outcome.error,
                    online = when {
                        outcome.networkError -> false
                        outcome.ok -> true
                        else -> it.online
                    },
                )
            }
        }
    }

    private fun isOnline(): Boolean {
        val capabilities = connectivityManager
            ?.getNetworkCapabilities(connectivityManager.activeNetwork)
            ?: return false
        return capabilities.hasInternetCapability()
    }

    private fun NetworkCapabilities.hasInternetCapability(): Boolean =
        hasCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET)
}
