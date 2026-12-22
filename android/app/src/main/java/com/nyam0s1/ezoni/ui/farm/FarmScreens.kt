package com.nyam0s1.ezoni.ui.farm

import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Delete
import androidx.compose.material.icons.filled.Refresh
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import com.nyam0s1.ezoni.data.AlertItem
import com.nyam0s1.ezoni.data.Alerts
import com.nyam0s1.ezoni.data.FarmSnapshot
import com.nyam0s1.ezoni.data.FarmStore
import com.nyam0s1.ezoni.data.LedgerRow
import com.nyam0s1.ezoni.data.Overview
import com.nyam0s1.ezoni.data.PendingMutation
import com.nyam0s1.ezoni.data.ReportSummary
import com.nyam0s1.ezoni.ui.theme.EzoniColors
import kotlinx.coroutines.launch
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale

// ---- Formatting and shared UI ------------------------------------------------

internal fun formatMoney(value: Double): String =
    "KES " + String.format(Locale.getDefault(), "%,.2f", value)

internal fun formatQty(value: Double): String =
    if (value == Math.floor(value) && !value.isInfinite()) value.toLong().toString()
    else String.format(Locale.getDefault(), "%.2f", value)

internal fun formatTime(millis: Long): String =
    SimpleDateFormat("HH:mm", Locale.getDefault()).format(Date(millis))

internal fun prettyDate(iso: String?): String {
    if (iso.isNullOrBlank()) return "—"
    return runCatching {
        val parser = SimpleDateFormat("yyyy-MM-dd'T'HH:mm:ssXXX", Locale.getDefault())
        val date = parser.parse(iso) ?: return iso.take(16).replace('T', ' ')
        SimpleDateFormat("dd MMM HH:mm", Locale.getDefault()).format(date)
    }.getOrDefault(iso.take(16).replace('T', ' '))
}

@Composable
internal fun Panel(
    modifier: Modifier = Modifier,
    content: @Composable ColumnScope.() -> Unit,
) {
    Column(
        modifier = modifier
            .fillMaxWidth()
            .clip(RoundedCornerShape(14.dp))
            .background(EzoniColors.Surface)
            .padding(14.dp),
        content = content,
    )
}

@Composable
internal fun EmptyState(title: String, detail: String) {
    Column(
        modifier = Modifier.fillMaxWidth().padding(vertical = 40.dp),
        horizontalAlignment = Alignment.CenterHorizontally,
    ) {
        Text(title, color = EzoniColors.Text, style = MaterialTheme.typography.titleMedium)
        Spacer(Modifier.height(6.dp))
        Text(detail, color = EzoniColors.MutedText, textAlign = TextAlign.Center)
    }
}

@Composable
internal fun Pill(text: String, color: Color) {
    Text(
        text = text,
        style = MaterialTheme.typography.labelSmall,
        color = color,
        modifier = Modifier
            .clip(RoundedCornerShape(6.dp))
            .background(color.copy(alpha = 0.14f))
            .padding(horizontal = 8.dp, vertical = 3.dp),
    )
}

@Composable
internal fun Field(
    value: String,
    onChange: (String) -> Unit,
    label: String,
    modifier: Modifier = Modifier,
    keyboardType: KeyboardType = KeyboardType.Text,
) {
    OutlinedTextField(
        value = value,
        onValueChange = onChange,
        label = { Text(label) },
        singleLine = true,
        keyboardOptions = KeyboardOptions(keyboardType = keyboardType),
        modifier = modifier.fillMaxWidth(),
    )
}

@Composable
internal fun StatusPill(status: String) {
    val color = when (status.lowercase()) {
        "active" -> EzoniColors.Leaf
        "sick" -> EzoniColors.Warning
        "deceased", "sold" -> EzoniColors.Error
        else -> EzoniColors.MutedText
    }
    Pill(status, color)
}

// ---- Overview ----------------------------------------------------------------

@Composable
internal fun OverviewScreen(snapshot: FarmSnapshot, onNavigate: (FarmDestination) -> Unit) {
    val overview = snapshot.overview
    LazyColumn(
        modifier = Modifier.fillMaxSize(),
        contentPadding = PaddingValues(16.dp),
        verticalArrangement = Arrangement.spacedBy(12.dp),
    ) {
        if (overview == null) {
            item {
                EmptyState(
                    "No data saved yet",
                    "Connect to the internet and tap refresh to download farm data.",
                )
            }
        } else {
            item { OverviewMetrics(overview) }
            item {
                Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
                    QuickLink("Livestock", Modifier.weight(1f)) { onNavigate(FarmDestination.LIVESTOCK) }
                    QuickLink("Inventory", Modifier.weight(1f)) { onNavigate(FarmDestination.INVENTORY) }
                }
            }
            item {
                Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
                    QuickLink("Produce", Modifier.weight(1f)) { onNavigate(FarmDestination.PRODUCE) }
                    QuickLink("Reports", Modifier.weight(1f)) { onNavigate(FarmDestination.REPORTS) }
                }
            }
            item {
                Row(
                    modifier = Modifier.fillMaxWidth(),
                    verticalAlignment = Alignment.CenterVertically,
                ) {
                    Text(
                        "Recent activity",
                        color = EzoniColors.Text,
                        style = MaterialTheme.typography.titleSmall,
                        fontWeight = FontWeight.Bold,
                        modifier = Modifier.weight(1f),
                    )
                    TextButton(onClick = { onNavigate(FarmDestination.SALES) }) {
                        Text("All sales", color = EzoniColors.Leaf)
                    }
                }
            }
            if (overview.recent.isEmpty()) {
                item { EmptyState("No activity yet", "Sales and harvests will appear here.") }
            } else {
                items(overview.recent, key = { "recent-${it.id}" }) { row -> LedgerCard(row) }
            }
            item {
                Text(
                    text = "Last updated " + prettyDate(
                        snapshot.cachedAt.let { if (it > 0) isoFromMillis(it) else null },
                    ),
                    color = EzoniColors.MutedText,
                    style = MaterialTheme.typography.bodySmall,
                    modifier = Modifier.padding(top = 4.dp),
                )
            }
        }
    }
}

private fun isoFromMillis(millis: Long): String =
    SimpleDateFormat("yyyy-MM-dd'T'HH:mm:ssXXX", Locale.getDefault()).format(Date(millis))

@Composable
private fun OverviewMetrics(overview: Overview) {
    Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
        Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
            MetricCard("Today's revenue", formatMoney(overview.revenueToday), Modifier.weight(1f))
            MetricCard("Production today", formatQty(overview.productionToday), Modifier.weight(1f))
        }
        Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
            MetricCard("Active animals", overview.activeAnimals.toString(), Modifier.weight(1f))
            MetricCard(
                "Alerts",
                overview.totalAlerts.toString(),
                Modifier.weight(1f),
                highlight = overview.totalAlerts > 0,
            )
        }
    }
}

@Composable
private fun MetricCard(
    label: String,
    value: String,
    modifier: Modifier = Modifier,
    highlight: Boolean = false,
) {
    Panel(modifier = modifier) {
        Text(label, color = EzoniColors.MutedText, style = MaterialTheme.typography.bodySmall)
        Spacer(Modifier.height(6.dp))
        Text(
            text = value,
            color = if (highlight) EzoniColors.Warning else EzoniColors.Text,
            style = MaterialTheme.typography.titleLarge,
            fontWeight = FontWeight.Bold,
        )
    }
}

@Composable
private fun QuickLink(label: String, modifier: Modifier = Modifier, onClick: () -> Unit) {
    OutlinedButton(
        onClick = onClick,
        modifier = modifier,
        shape = RoundedCornerShape(12.dp),
    ) {
        Text(label, color = EzoniColors.Leaf)
    }
}

@Composable
internal fun LedgerCard(row: LedgerRow) {
    Panel {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Column(modifier = Modifier.weight(1f)) {
                Text(
                    row.productName.ifBlank { "Record" },
                    color = EzoniColors.Text,
                    fontWeight = FontWeight.SemiBold,
                )
                Text(
                    "${row.actionType} · ${formatQty(row.quantity)} ${row.unit} · ${row.customerName ?: "—"}",
                    color = EzoniColors.MutedText,
                    style = MaterialTheme.typography.bodySmall,
                )
            }
            Column(horizontalAlignment = Alignment.End) {
                Text(
                    formatMoney(row.totalRevenue),
                    color = if (row.totalRevenue > 0) EzoniColors.Leaf else EzoniColors.MutedText,
                    fontWeight = FontWeight.SemiBold,
                )
                Text(
                    prettyDate(row.logDate),
                    color = EzoniColors.MutedText,
                    style = MaterialTheme.typography.bodySmall,
                )
            }
        }
    }
}

// ---- Sales -------------------------------------------------------------------

@Composable
internal fun SalesScreen(snapshot: FarmSnapshot) {
    LazyColumn(
        modifier = Modifier.fillMaxSize(),
        contentPadding = PaddingValues(16.dp),
        verticalArrangement = Arrangement.spacedBy(10.dp),
    ) {
        if (snapshot.sales.isEmpty()) {
            item { EmptyState("No sales yet", "Sales, harvests and livestock sales appear here.") }
        } else {
            items(snapshot.sales, key = { "sale-${it.id}" }) { row -> LedgerCard(row) }
        }
    }
}

// ---- Alerts ------------------------------------------------------------------

@Composable
internal fun AlertsScreen(snapshot: FarmSnapshot) {
    val alerts = snapshot.alerts
    LazyColumn(
        modifier = Modifier.fillMaxSize(),
        contentPadding = PaddingValues(16.dp),
        verticalArrangement = Arrangement.spacedBy(12.dp),
    ) {
        if (alerts.total == 0) {
            item { EmptyState("All good", "Nothing is at or below its warning level.") }
        }
        if (alerts.stock.isNotEmpty()) {
            item { AlertGroup("Low stock", alerts.stock) }
        }
        if (alerts.produce.isNotEmpty()) {
            item { AlertGroup("Low produce", alerts.produce) }
        }
        if (alerts.livestock.isNotEmpty()) {
            item { AlertGroup("Livestock below target", alerts.livestock) }
        }
    }
}

@Composable
private fun AlertGroup(title: String, items: List<AlertItem>) {
    Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
        Text(title, color = EzoniColors.Warning, fontWeight = FontWeight.Bold)
        items.forEach { item ->
            Panel {
                Row(verticalAlignment = Alignment.CenterVertically) {
                    Column(modifier = Modifier.weight(1f)) {
                        Text(item.name, color = EzoniColors.Text, fontWeight = FontWeight.SemiBold)
                        Text(item.category, color = EzoniColors.MutedText, style = MaterialTheme.typography.bodySmall)
                    }
                    Text(
                        "${formatQty(item.quantity)} / ${formatQty(item.minThreshold)} ${item.unit}",
                        color = EzoniColors.Error,
                        style = MaterialTheme.typography.bodySmall,
                    )
                }
            }
        }
    }
}

// ---- Reports -----------------------------------------------------------------

@Composable
internal fun ReportsScreen(snapshot: FarmSnapshot) {
    val report = snapshot.report
    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(12.dp),
    ) {
        if (report == null) {
            EmptyState("No report yet", "Sync while online to load the last 30 days.")
            return@Column
        }
        Text(
            "${report.start} to ${report.end}",
            color = EzoniColors.MutedText,
            style = MaterialTheme.typography.bodySmall,
        )
        Panel {
            ReportRow("Income", formatMoney(report.income), EzoniColors.Leaf)
            ReportRow("Expenses", formatMoney(report.expenses), EzoniColors.Warning)
            ReportRow("Net profit", formatMoney(report.netProfit), EzoniColors.Text)
            ReportRow("Production units", formatQty(report.productionUnits), EzoniColors.Text)
        }
        if (report.chart.isNotEmpty()) {
            Text("Daily income", color = EzoniColors.Text, fontWeight = FontWeight.Bold)
            ReportChart(report)
        }
    }
}

@Composable
private fun ReportRow(label: String, value: String, valueColor: Color) {
    Row(
        modifier = Modifier.fillMaxWidth().padding(vertical = 6.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Text(label, color = EzoniColors.MutedText, modifier = Modifier.weight(1f))
        Text(value, color = valueColor, fontWeight = FontWeight.SemiBold)
    }
}

@Composable
private fun ReportChart(report: ReportSummary) {
    val max = report.chart.maxOfOrNull { it.income }?.takeIf { it > 0 } ?: 1.0
    Column(verticalArrangement = Arrangement.spacedBy(6.dp)) {
        report.chart.forEach { point ->
            Row(verticalAlignment = Alignment.CenterVertically) {
                Text(
                    point.date.takeLast(5),
                    color = EzoniColors.MutedText,
                    style = MaterialTheme.typography.bodySmall,
                    modifier = Modifier.width(48.dp),
                )
                Box(
                    modifier = Modifier
                        .weight(1f)
                        .height(10.dp)
                        .clip(RoundedCornerShape(5.dp))
                        .background(EzoniColors.SurfaceVariant),
                ) {
                    val fraction = (point.income / max).coerceIn(0.0, 1.0).toFloat()
                    if (fraction > 0f) {
                        Box(
                            modifier = Modifier
                                .fillMaxWidth(fraction)
                                .height(10.dp)
                                .background(EzoniColors.Leaf),
                        )
                    }
                }
                Spacer(Modifier.width(8.dp))
                Text(
                    formatQty(point.income),
                    color = EzoniColors.Text,
                    style = MaterialTheme.typography.bodySmall,
                )
            }
        }
    }
}

// ---- Profile -----------------------------------------------------------------

@Composable
internal fun ProfileScreen(store: FarmStore, snapshot: FarmSnapshot) {
    val scope = rememberCoroutineScope()
    val account = snapshot.account
    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(12.dp),
    ) {
        Panel {
            Text("Account", color = EzoniColors.MutedText, style = MaterialTheme.typography.bodySmall)
            Spacer(Modifier.height(6.dp))
            Text(account?.username ?: "—", color = EzoniColors.Text, style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.Bold)
            Text(account?.email ?: "—", color = EzoniColors.MutedText)
            Spacer(Modifier.height(8.dp))
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                Pill(account?.role ?: "user", EzoniColors.Leaf)
                Pill(account?.status ?: "active", EzoniColors.Leaf)
            }
        }
        Button(
            onClick = { scope.launch { store.signOut() } },
            colors = ButtonDefaults.buttonColors(
                containerColor = EzoniColors.Error,
                contentColor = EzoniColors.Background,
            ),
            shape = RoundedCornerShape(10.dp),
            modifier = Modifier.fillMaxWidth(),
        ) {
            Text("Sign out", fontWeight = FontWeight.Bold)
        }
        Text(
            "Signing out revokes this device's token. Offline data stays on this device but the next sign-in is required to sync.",
            color = EzoniColors.MutedText,
            style = MaterialTheme.typography.bodySmall,
        )
    }
}

// ---- More / sync queue -------------------------------------------------------

@Composable
internal fun MoreScreen(
    store: FarmStore,
    snapshot: FarmSnapshot,
    onNavigate: (FarmDestination) -> Unit,
    onOpenWebsite: () -> Unit,
) {
    var showQueue by remember { mutableStateOf(false) }
    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(10.dp),
    ) {
        MoreItem("Sales ledger", "Synced sales and harvests") { onNavigate(FarmDestination.SALES) }
        MoreItem("Alerts", "${snapshot.alerts.total} item(s) below target") { onNavigate(FarmDestination.ALERTS) }
        MoreItem("Reports", "Income, expenses and production") { onNavigate(FarmDestination.REPORTS) }
        MoreItem("Profile", snapshot.account?.username ?: "Account") { onNavigate(FarmDestination.PROFILE) }
        MoreItem("Open website", "Use the full web version") { onOpenWebsite() }
        MoreItem(
            title = "Sync queue",
            detail = "Pending writes and any rejected changes",
            onClick = { showQueue = !showQueue },
        )
        if (showQueue) {
            SyncQueue(store)
        }
    }
}

@Composable
private fun MoreItem(title: String, detail: String, onClick: () -> Unit) {
    Panel(modifier = Modifier.clickable(onClick = onClick)) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Column(modifier = Modifier.weight(1f)) {
                Text(title, color = EzoniColors.Text, fontWeight = FontWeight.SemiBold)
                Text(detail, color = EzoniColors.MutedText, style = MaterialTheme.typography.bodySmall)
            }
            Text("›", color = EzoniColors.Leaf, style = MaterialTheme.typography.titleLarge)
        }
    }
}

@Composable
private fun SyncQueue(store: FarmStore) {
    val pending = store.pending()
    val failed = pending.count { it.failed }
    Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
        if (pending.isEmpty()) {
            Text(
                "Nothing is waiting to sync.",
                color = EzoniColors.MutedText,
                style = MaterialTheme.typography.bodySmall,
            )
        }
        pending.forEach { item ->
            PendingCard(
                item = item,
                onDiscard = {
                    store.discard(item.id)
                },
                onRetry = { store.retryFailed() },
            )
        }
        if (failed > 0) {
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                OutlinedButton(onClick = { store.retryFailed() }) {
                    Icon(Icons.Default.Refresh, contentDescription = null, modifier = Modifier.size(16.dp))
                    Spacer(Modifier.width(6.dp))
                    Text("Retry rejected")
                }
                OutlinedButton(onClick = { store.clearOutbox() }) {
                    Icon(Icons.Default.Delete, contentDescription = null, modifier = Modifier.size(16.dp))
                    Spacer(Modifier.width(6.dp))
                    Text("Clear queue")
                }
            }
        }
        Spacer(Modifier.height(8.dp))
    }
}

@Composable
private fun PendingCard(item: PendingMutation, onDiscard: () -> Unit, onRetry: () -> Unit) {
    val tint = if (item.failed) EzoniColors.Error else EzoniColors.Warning
    Panel {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Column(modifier = Modifier.weight(1f)) {
                Row(verticalAlignment = Alignment.CenterVertically) {
                    Pill(if (item.failed) "Rejected" else "Pending", tint)
                    Spacer(Modifier.width(8.dp))
                    Text(item.kind, color = EzoniColors.MutedText, style = MaterialTheme.typography.bodySmall)
                }
                Spacer(Modifier.height(6.dp))
                Text(item.summary, color = EzoniColors.Text, fontWeight = FontWeight.SemiBold)
                if (item.failed && !item.lastError.isNullOrBlank()) {
                    Text(item.lastError, color = EzoniColors.Error, style = MaterialTheme.typography.bodySmall)
                    TextButton(onClick = onRetry) { Text("Retry", color = EzoniColors.Leaf) }
                } else if (item.attempts > 0 && !item.lastError.isNullOrBlank()) {
                    Text(item.lastError, color = EzoniColors.MutedText, style = MaterialTheme.typography.bodySmall)
                }
            }
            TextButton(onClick = onDiscard) {
                Text("Discard", color = EzoniColors.Error)
            }
        }
    }
}
