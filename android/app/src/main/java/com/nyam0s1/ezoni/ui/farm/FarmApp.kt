package com.nyam0s1.ezoni.ui.farm

import androidx.activity.compose.BackHandler
import androidx.compose.foundation.Image
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawing
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.CloudOff
import androidx.compose.material.icons.filled.Home
import androidx.compose.material.icons.filled.Inventory2
import androidx.compose.material.icons.filled.MoreHoriz
import androidx.compose.material.icons.filled.Pets
import androidx.compose.material.icons.filled.Refresh
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.NavigationBar
import androidx.compose.material3.NavigationBarItem
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.res.painterResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.input.PasswordVisualTransformation
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import com.nyam0s1.ezoni.R
import com.nyam0s1.ezoni.data.FarmSnapshot
import com.nyam0s1.ezoni.data.FarmStore
import com.nyam0s1.ezoni.data.SyncState
import com.nyam0s1.ezoni.ui.theme.EzoniColors
import kotlinx.coroutines.launch

internal enum class FarmDestination(val label: String) {
    OVERVIEW("Overview"),
    LIVESTOCK("Livestock"),
    INVENTORY("Inventory"),
    PRODUCE("Produce"),
    SALES("Sales"),
    ALERTS("Alerts"),
    REPORTS("Reports"),
    PROFILE("Profile"),
    MORE("More"),
}

private val mainDestinations = listOf(
    FarmDestination.OVERVIEW,
    FarmDestination.LIVESTOCK,
    FarmDestination.INVENTORY,
    FarmDestination.MORE,
)

/** Sign-in gate used when the device has no valid bearer token. */
@Composable
internal fun LoginScreen(
    store: FarmStore,
    syncState: SyncState,
    onOpenWebsite: () -> Unit,
) {
    val scope = rememberCoroutineScope()
    var username by rememberSaveable { mutableStateOf("") }
    var password by remember { mutableStateOf("") }
    var submitting by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf<String?>(null) }

    Column(
        modifier = Modifier
            .fillMaxSize()
            .background(EzoniColors.Background)
            .padding(horizontal = 28.dp, vertical = 32.dp),
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.Center,
    ) {
        Image(
            painter = painterResource(R.drawable.ezoni_logo),
            contentDescription = "EZONI Farm logo",
            modifier = Modifier.size(72.dp).clip(CircleShape),
        )
        Spacer(Modifier.height(16.dp))
        Text(
            text = "EZONI FARM",
            style = MaterialTheme.typography.headlineSmall,
            color = EzoniColors.Leaf,
            fontWeight = FontWeight.Bold,
        )
        Spacer(Modifier.height(6.dp))
        Text(
            text = "Sign in to sync this device with the farm database.",
            style = MaterialTheme.typography.bodyMedium,
            color = EzoniColors.MutedText,
            textAlign = TextAlign.Center,
        )
        Spacer(Modifier.height(24.dp))
        OutlinedTextField(
            value = username,
            onValueChange = { username = it; error = null },
            label = { Text("Username or email") },
            singleLine = true,
            modifier = Modifier.fillMaxWidth(),
        )
        Spacer(Modifier.height(12.dp))
        OutlinedTextField(
            value = password,
            onValueChange = { password = it; error = null },
            label = { Text("Password") },
            singleLine = true,
            visualTransformation = PasswordVisualTransformation(),
            keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Password),
            modifier = Modifier.fillMaxWidth(),
        )
        val message = error ?: syncState.error
        if (message != null) {
            Spacer(Modifier.height(10.dp))
            Text(
                text = message,
                style = MaterialTheme.typography.bodySmall,
                color = EzoniColors.Error,
                textAlign = TextAlign.Center,
            )
        }
        Spacer(Modifier.height(20.dp))
        Button(
            onClick = {
                submitting = true
                error = null
                scope.launch {
                    val result = store.signIn(username, password)
                    submitting = false
                    result.onFailure { error = it.message ?: "Sign-in failed." }
                }
            },
            enabled = !submitting && username.isNotBlank() && password.isNotEmpty(),
            colors = ButtonDefaults.buttonColors(
                containerColor = EzoniColors.Leaf,
                contentColor = EzoniColors.Background,
            ),
            shape = RoundedCornerShape(10.dp),
            modifier = Modifier.fillMaxWidth(),
        ) {
            if (submitting) {
                CircularProgressIndicator(
                    color = EzoniColors.Background,
                    strokeWidth = 2.dp,
                    modifier = Modifier.size(18.dp),
                )
            } else {
                Text("Sign in", fontWeight = FontWeight.Bold)
            }
        }
        Spacer(Modifier.height(8.dp))
        Text(
            text = "Previously synced data stays on this device and is shown offline.",
            style = MaterialTheme.typography.bodySmall,
            color = EzoniColors.MutedText,
            textAlign = TextAlign.Center,
        )
        Spacer(Modifier.height(12.dp))
        TextButton(onClick = onOpenWebsite) {
            Text("Open website instead", color = EzoniColors.Leaf)
        }
    }
}

@Composable
internal fun FarmApp(
    store: FarmStore,
    snapshot: FarmSnapshot,
    syncState: SyncState,
    onOpenWebsite: () -> Unit,
) {
    var destinationName by rememberSaveable { mutableStateOf(FarmDestination.OVERVIEW.name) }
    val destination = remember(destinationName) { FarmDestination.valueOf(destinationName) }

    BackHandler(enabled = destination != FarmDestination.OVERVIEW) {
        destinationName = FarmDestination.OVERVIEW.name
    }

    Scaffold(
        containerColor = EzoniColors.Background,
        contentWindowInsets = WindowInsets.safeDrawing,
        bottomBar = {
            NavigationBar(containerColor = EzoniColors.Surface) {
                mainDestinations.forEach { item ->
                    NavigationBarItem(
                        selected = isSelected(item, destination),
                        onClick = { destinationName = item.name },
                        icon = {
                            Icon(
                                imageVector = when (item) {
                                    FarmDestination.OVERVIEW -> Icons.Default.Home
                                    FarmDestination.LIVESTOCK -> Icons.Default.Pets
                                    FarmDestination.INVENTORY -> Icons.Default.Inventory2
                                    else -> Icons.Default.MoreHoriz
                                },
                                contentDescription = item.label,
                            )
                        },
                        label = { Text(item.label) },
                    )
                }
            }
        },
    ) { contentPadding ->
        Column(
            modifier = Modifier
                .fillMaxSize()
                .padding(contentPadding),
        ) {
            FarmHeader(
                title = if (destination == FarmDestination.OVERVIEW) "EZONI FARM" else destination.label,
                syncState = syncState,
                onSync = { store.syncNow() },
                onBack = if (destination != FarmDestination.OVERVIEW && destination !in mainDestinations) {
                    { destinationName = FarmDestination.OVERVIEW.name }
                } else null,
            )
            SyncBanner(store, syncState)
            Box(modifier = Modifier.weight(1f)) {
                when (destination) {
                    FarmDestination.OVERVIEW -> OverviewScreen(
                        snapshot = snapshot,
                        onNavigate = { destinationName = it.name },
                    )
                    FarmDestination.LIVESTOCK -> LivestockScreen(store, snapshot)
                    FarmDestination.INVENTORY -> InventoryScreen(store, snapshot)
                    FarmDestination.PRODUCE -> ProduceScreen(store, snapshot)
                    FarmDestination.SALES -> SalesScreen(snapshot)
                    FarmDestination.ALERTS -> AlertsScreen(snapshot)
                    FarmDestination.REPORTS -> ReportsScreen(snapshot)
                    FarmDestination.PROFILE -> ProfileScreen(store, snapshot)
                    FarmDestination.MORE -> MoreScreen(
                        store = store,
                        snapshot = snapshot,
                        onNavigate = { destinationName = it.name },
                        onOpenWebsite = onOpenWebsite,
                    )
                }
            }
        }
    }
}

@Composable
private fun FarmHeader(
    title: String,
    syncState: SyncState,
    onSync: () -> Unit,
    onBack: (() -> Unit)?,
) {
    Row(
        modifier = Modifier
            .fillMaxWidth()
            .padding(horizontal = 16.dp, vertical = 12.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        if (onBack != null) {
            TextButton(onClick = onBack) {
                Text("Back", color = EzoniColors.Leaf)
            }
        } else {
            Image(
                painter = painterResource(R.drawable.ezoni_logo),
                contentDescription = "EZONI Farm logo",
                modifier = Modifier.size(42.dp).clip(CircleShape),
            )
        }
        Spacer(Modifier.width(10.dp))
        Column(modifier = Modifier.weight(1f)) {
            Text(
                text = title,
                style = MaterialTheme.typography.titleMedium,
                fontWeight = FontWeight.Bold,
                color = EzoniColors.Text,
            )
            Text(
                text = syncState.subtitle(),
                style = MaterialTheme.typography.bodySmall,
                color = if (syncState.error != null) EzoniColors.Error else EzoniColors.MutedText,
            )
        }
        IconButton(onClick = onSync, enabled = !syncState.syncing) {
            if (syncState.syncing) {
                CircularProgressIndicator(
                    color = EzoniColors.Leaf,
                    strokeWidth = 2.dp,
                    modifier = Modifier.size(18.dp),
                )
            } else {
                Icon(
                    imageVector = Icons.Default.Refresh,
                    contentDescription = "Sync now",
                    tint = EzoniColors.Leaf,
                )
            }
        }
    }
}

private fun SyncState.subtitle(): String = when {
    syncing -> "Syncing with the farm database…"
    !online -> if (pending > 0) "Offline · $pending waiting to sync" else "Offline · showing saved data"
    error != null -> "Sync needs attention"
    pending > 0 -> "$pending waiting to sync"
    lastSyncedAt > 0 -> "Synced " + formatTime(lastSyncedAt)
    else -> "Saved on this device"
}

@Composable
private fun SyncBanner(store: FarmStore, syncState: SyncState) {
    val showBanner = syncState.syncing || !syncState.online || syncState.pending > 0 ||
        syncState.failed > 0 || syncState.error != null
    if (!showBanner) return

    val background = when {
        syncState.error != null || syncState.failed > 0 -> Color(0xFF3A2320)
        !syncState.online -> Color(0xFF2A2A1C)
        else -> EzoniColors.LeafSoft
    }
    Row(
        modifier = Modifier
            .fillMaxWidth()
            .background(background)
            .padding(horizontal = 16.dp, vertical = 8.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Icon(
            imageVector = Icons.Default.CloudOff,
            contentDescription = null,
            tint = if (syncState.error != null || syncState.failed > 0) EzoniColors.Error else EzoniColors.Warning,
            modifier = Modifier.size(18.dp),
        )
        Spacer(Modifier.width(8.dp))
        Text(
            text = buildBannerMessage(syncState),
            style = MaterialTheme.typography.bodySmall,
            color = EzoniColors.Text,
            modifier = Modifier.weight(1f),
        )
        TextButton(onClick = { store.syncNow() }, enabled = !syncState.syncing) {
            Text("Sync", color = EzoniColors.Leaf)
        }
    }
}

private fun buildBannerMessage(syncState: SyncState): String = when {
    syncState.failed > 0 ->
        "${syncState.failed} change(s) were rejected. Open More → Sync queue to review."
    syncState.error != null -> syncState.error
    !syncState.online && syncState.pending > 0 ->
        "Offline. ${syncState.pending} change(s) saved on this device will sync automatically."
    !syncState.online -> "Offline. You are viewing data saved on this device."
    syncState.pending > 0 -> "${syncState.pending} change(s) waiting to sync."
    syncState.syncing -> "Syncing…"
    else -> ""
}

private fun isSelected(item: FarmDestination, current: FarmDestination): Boolean = when (item) {
    FarmDestination.MORE -> current in setOf(
        FarmDestination.MORE,
        FarmDestination.PRODUCE,
        FarmDestination.SALES,
        FarmDestination.ALERTS,
        FarmDestination.REPORTS,
        FarmDestination.PROFILE,
    )
    else -> item == current
}
