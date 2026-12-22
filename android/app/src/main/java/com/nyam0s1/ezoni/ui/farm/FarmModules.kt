package com.nyam0s1.ezoni.ui.farm

import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Add
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.FloatingActionButton
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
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
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import com.nyam0s1.ezoni.data.Animal
import com.nyam0s1.ezoni.data.FarmSnapshot
import com.nyam0s1.ezoni.data.FarmStore
import com.nyam0s1.ezoni.data.ProduceItem
import com.nyam0s1.ezoni.data.StockItem
import com.nyam0s1.ezoni.ui.theme.EzoniColors
import kotlinx.coroutines.launch

// ---- Livestock ---------------------------------------------------------------

internal data class AnimalForm(
    val tagId: String,
    val name: String,
    val species: String,
    val gender: String,
    val breed: String?,
    val buyingPrice: Double,
    val dob: String?,
    val quantity: Int,
)

@Composable
internal fun LivestockScreen(store: FarmStore, snapshot: FarmSnapshot) {
    val scope = rememberCoroutineScope()
    var showAdd by remember { mutableStateOf(false) }
    var selected by remember { mutableStateOf<Animal?>(null) }
    val speciesOptions = snapshot.settings?.species?.map { it.name }.orEmpty()

    Box(Modifier.fillMaxSize()) {
        LazyColumn(
            modifier = Modifier.fillMaxSize(),
            contentPadding = PaddingValues(16.dp),
            verticalArrangement = Arrangement.spacedBy(10.dp),
        ) {
            if (snapshot.animals.isEmpty()) {
                item {
                    EmptyState(
                        "No animals yet",
                        "Tap + to register an animal. Changes are saved on this device and synced when online.",
                    )
                }
            } else {
                items(snapshot.animals, key = { "animal-${it.id}" }) { animal ->
                    AnimalCard(animal) { selected = animal }
                }
            }
            item { Spacer(Modifier.height(80.dp)) }
        }
        FloatingActionButton(
            onClick = { showAdd = true },
            modifier = Modifier.align(Alignment.BottomEnd).padding(16.dp),
            containerColor = EzoniColors.Leaf,
            contentColor = EzoniColors.Background,
        ) {
            Icon(Icons.Default.Add, contentDescription = "Add animal")
        }
    }

    if (showAdd) {
        AddAnimalDialog(
            speciesOptions = speciesOptions,
            onDismiss = { showAdd = false },
            onSubmit = { form ->
                showAdd = false
                scope.launch {
                    store.mutate {
                        enqueueCreateAnimal(
                            tagId = form.tagId,
                            name = form.name,
                            species = form.species,
                            gender = form.gender,
                            breed = form.breed,
                            buyingPrice = form.buyingPrice,
                            dob = form.dob,
                            quantity = form.quantity,
                        )
                    }
                }
            },
        )
    }

    selected?.let { animal ->
        AnimalActionDialog(
            animal = animal,
            onDismiss = { selected = null },
            onStatus = { status ->
                selected = null
                scope.launch { store.mutate { enqueueAnimalStatus(animal, status) } }
            },
            onSell = { quantity, price, customer ->
                selected = null
                scope.launch {
                    store.mutate { enqueueAnimalSale(animal, quantity, price, customer) }
                }
            },
        )
    }
}

@Composable
private fun AnimalCard(animal: Animal, onClick: () -> Unit) {
    Panel(modifier = Modifier.clickable(onClick = onClick)) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Column(modifier = Modifier.weight(1f)) {
                Row(verticalAlignment = Alignment.CenterVertically) {
                    Text(
                        animal.tagId,
                        color = EzoniColors.Text,
                        fontWeight = FontWeight.Bold,
                    )
                    Spacer(Modifier.width(8.dp))
                    StatusPill(animal.status)
                }
                Spacer(Modifier.height(4.dp))
                Text(
                    "${animal.name} · ${animal.species} · ${animal.gender}",
                    color = EzoniColors.MutedText,
                    style = MaterialTheme.typography.bodySmall,
                )
                if (!animal.breed.isNullOrBlank()) {
                    Text(
                        "Breed: ${animal.breed}",
                        color = EzoniColors.MutedText,
                        style = MaterialTheme.typography.bodySmall,
                    )
                }
            }
            Column(horizontalAlignment = Alignment.End) {
                Text(
                    "${animal.quantity} head",
                    color = EzoniColors.Leaf,
                    fontWeight = FontWeight.SemiBold,
                )
                Text(
                    formatMoney(animal.buyingPrice),
                    color = EzoniColors.MutedText,
                    style = MaterialTheme.typography.bodySmall,
                )
            }
        }
    }
}

// ---- Inventory ---------------------------------------------------------------

internal data class StockForm(
    val name: String,
    val unit: String,
    val category: String,
    val quantity: Double,
    val unitCost: Double,
    val minThreshold: Int,
)

@Composable
internal fun InventoryScreen(store: FarmStore, snapshot: FarmSnapshot) {
    val scope = rememberCoroutineScope()
    var showAdd by remember { mutableStateOf(false) }
    var selected by remember { mutableStateOf<StockItem?>(null) }
    val settings = snapshot.settings

    Box(Modifier.fillMaxSize()) {
        LazyColumn(
            modifier = Modifier.fillMaxSize(),
            contentPadding = PaddingValues(16.dp),
            verticalArrangement = Arrangement.spacedBy(10.dp),
        ) {
            if (snapshot.stock.isEmpty()) {
                item {
                    EmptyState(
                        "No stock items yet",
                        "Tap + to add an inventory item. Changes are saved on this device and synced when online.",
                    )
                }
            } else {
                items(snapshot.stock, key = { "stock-${it.id}" }) { item ->
                    StockCard(item) { selected = item }
                }
            }
            item { Spacer(Modifier.height(80.dp)) }
        }
        FloatingActionButton(
            onClick = { showAdd = true },
            modifier = Modifier.align(Alignment.BottomEnd).padding(16.dp),
            containerColor = EzoniColors.Leaf,
            contentColor = EzoniColors.Background,
        ) {
            Icon(Icons.Default.Add, contentDescription = "Add stock item")
        }
    }

    if (showAdd) {
        AddStockDialog(
            categoryOptions = settings?.stockCategories?.map { it.value }.orEmpty(),
            unitOptions = settings?.units.orEmpty(),
            onDismiss = { showAdd = false },
            onSubmit = { form ->
                showAdd = false
                scope.launch {
                    store.mutate {
                        enqueueCreateStock(
                            name = form.name,
                            unit = form.unit,
                            category = form.category,
                            quantity = form.quantity,
                            unitCost = form.unitCost,
                            minThreshold = form.minThreshold,
                        )
                    }
                }
            },
        )
    }

    selected?.let { item ->
        StockActionDialog(
            item = item,
            onDismiss = { selected = null },
            onRestock = { quantity, sourceType, unitCost ->
                selected = null
                scope.launch {
                    store.mutate { enqueueRestock(item, quantity, sourceType, unitCost) }
                }
            },
            onUse = { quantity ->
                selected = null
                scope.launch { store.mutate { enqueueStockUse(item, quantity) } }
            },
        )
    }
}

@Composable
private fun StockCard(item: StockItem, onClick: () -> Unit) {
    Panel(modifier = Modifier.clickable(onClick = onClick)) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Column(modifier = Modifier.weight(1f)) {
                Row(verticalAlignment = Alignment.CenterVertically) {
                    Text(item.name, color = EzoniColors.Text, fontWeight = FontWeight.Bold)
                    if (item.isLow) {
                        Spacer(Modifier.width(8.dp))
                        Pill("LOW", EzoniColors.Warning)
                    }
                }
                Text(
                    "${item.category} · min ${formatQty(item.minThreshold)} ${item.unit}",
                    color = EzoniColors.MutedText,
                    style = MaterialTheme.typography.bodySmall,
                )
            }
            Text(
                "${formatQty(item.quantity)} ${item.unit}",
                color = if (item.isLow) EzoniColors.Warning else EzoniColors.Leaf,
                fontWeight = FontWeight.SemiBold,
            )
        }
    }
}

// ---- Produce -----------------------------------------------------------------

internal data class ProduceForm(
    val name: String,
    val unit: String,
    val category: String,
    val minThreshold: Int,
)

@Composable
internal fun ProduceScreen(store: FarmStore, snapshot: FarmSnapshot) {
    val scope = rememberCoroutineScope()
    var showAdd by remember { mutableStateOf(false) }
    var selected by remember { mutableStateOf<ProduceItem?>(null) }
    val settings = snapshot.settings

    Box(Modifier.fillMaxSize()) {
        LazyColumn(
            modifier = Modifier.fillMaxSize(),
            contentPadding = PaddingValues(16.dp),
            verticalArrangement = Arrangement.spacedBy(10.dp),
        ) {
            if (snapshot.produce.isEmpty()) {
                item {
                    EmptyState(
                        "No produce yet",
                        "Tap + to add a produce type. Changes are saved on this device and synced when online.",
                    )
                }
            } else {
                items(snapshot.produce, key = { "produce-${it.id}" }) { item ->
                    ProduceCard(item) { selected = item }
                }
            }
            item { Spacer(Modifier.height(80.dp)) }
        }
        FloatingActionButton(
            onClick = { showAdd = true },
            modifier = Modifier.align(Alignment.BottomEnd).padding(16.dp),
            containerColor = EzoniColors.Leaf,
            contentColor = EzoniColors.Background,
        ) {
            Icon(Icons.Default.Add, contentDescription = "Add produce")
        }
    }

    if (showAdd) {
        AddProduceDialog(
            categoryOptions = settings?.produceCategories?.map { it.value }.orEmpty(),
            unitOptions = settings?.units.orEmpty(),
            onDismiss = { showAdd = false },
            onSubmit = { form ->
                showAdd = false
                scope.launch {
                    store.mutate {
                        enqueueCreateProduce(form.name, form.unit, form.category, form.minThreshold)
                    }
                }
            },
        )
    }

    selected?.let { item ->
        ProduceActionDialog(
            item = item,
            onDismiss = { selected = null },
            onHarvest = { quantity ->
                selected = null
                scope.launch { store.mutate { enqueueHarvest(item, quantity) } }
            },
            onSell = { quantity, price, customer ->
                selected = null
                scope.launch { store.mutate { enqueueProduceSale(item, quantity, price, customer) } }
            },
        )
    }
}

@Composable
private fun ProduceCard(item: ProduceItem, onClick: () -> Unit) {
    Panel(modifier = Modifier.clickable(onClick = onClick)) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Column(modifier = Modifier.weight(1f)) {
                Row(verticalAlignment = Alignment.CenterVertically) {
                    Text(item.name, color = EzoniColors.Text, fontWeight = FontWeight.Bold)
                    if (item.isLow) {
                        Spacer(Modifier.width(8.dp))
                        Pill("LOW", EzoniColors.Warning)
                    }
                }
                Text(
                    "${item.category} · min ${formatQty(item.minThreshold)} ${item.unit}",
                    color = EzoniColors.MutedText,
                    style = MaterialTheme.typography.bodySmall,
                )
            }
            Text(
                "${formatQty(item.quantity)} ${item.unit}",
                color = if (item.isLow) EzoniColors.Warning else EzoniColors.Leaf,
                fontWeight = FontWeight.SemiBold,
            )
        }
    }
}

// ---- Dialogs -----------------------------------------------------------------

@Composable
private fun ChoiceRow(options: List<String>, selected: String, onSelect: (String) -> Unit) {
    Row(
        modifier = Modifier.fillMaxWidth(),
        horizontalArrangement = Arrangement.spacedBy(8.dp),
    ) {
        options.forEach { option ->
            val active = option.equals(selected, ignoreCase = true)
            if (active) {
                Button(
                    onClick = {},
                    modifier = Modifier.weight(1f),
                    contentPadding = PaddingValues(horizontal = 8.dp, vertical = 10.dp),
                    colors = ButtonDefaults.buttonColors(
                        containerColor = EzoniColors.Leaf,
                        contentColor = EzoniColors.Background,
                    ),
                    shape = RoundedCornerShape(10.dp),
                ) { Text(option, fontWeight = FontWeight.Bold) }
            } else {
                OutlinedButton(
                    onClick = { onSelect(option) },
                    modifier = Modifier.weight(1f),
                    contentPadding = PaddingValues(horizontal = 8.dp, vertical = 10.dp),
                    shape = RoundedCornerShape(10.dp),
                ) { Text(option, color = EzoniColors.Text) }
            }
        }
    }
}

@Composable
private fun DialogShell(
    title: String,
    onDismiss: () -> Unit,
    confirmLabel: String,
    confirmEnabled: Boolean,
    onConfirm: () -> Unit,
    content: @Composable () -> Unit,
) {
    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text(title, color = EzoniColors.Text) },
        text = {
            Column(
                modifier = Modifier.verticalScroll(rememberScrollState()),
                verticalArrangement = Arrangement.spacedBy(10.dp),
            ) { content() }
        },
        confirmButton = {
            Button(
                onClick = onConfirm,
                enabled = confirmEnabled,
                colors = ButtonDefaults.buttonColors(
                    containerColor = EzoniColors.Leaf,
                    contentColor = EzoniColors.Background,
                ),
            ) { Text(confirmLabel, fontWeight = FontWeight.Bold) }
        },
        dismissButton = {
            TextButton(onClick = onDismiss) { Text("Cancel", color = EzoniColors.MutedText) }
        },
        containerColor = EzoniColors.Surface,
    )
}

@Composable
private fun AddAnimalDialog(
    speciesOptions: List<String>,
    onDismiss: () -> Unit,
    onSubmit: (AnimalForm) -> Unit,
) {
    var tagId by remember { mutableStateOf("") }
    var name by remember { mutableStateOf("") }
    var species by remember { mutableStateOf(speciesOptions.firstOrNull().orEmpty()) }
    var gender by remember { mutableStateOf("Female") }
    var breed by remember { mutableStateOf("") }
    var buyingPrice by remember { mutableStateOf("") }
    var dob by remember { mutableStateOf("") }
    var quantity by remember { mutableStateOf("1") }

    val priceValue = buyingPrice.toDoubleOrNull()
    val quantityValue = quantity.toIntOrNull()
    val valid = tagId.isNotBlank() && name.isNotBlank() && species.isNotBlank() &&
        (buyingPrice.isBlank() || (priceValue != null && priceValue >= 0)) &&
        quantityValue != null && quantityValue >= 1 &&
        (dob.isBlank() || Regex("^\\d{4}-\\d{2}-\\d{2}$").matches(dob))

    DialogShell(
        title = "Register animal",
        onDismiss = onDismiss,
        confirmLabel = "Save",
        confirmEnabled = valid,
        onConfirm = {
            onSubmit(
                AnimalForm(
                    tagId = tagId.trim(),
                    name = name.trim(),
                    species = species.trim(),
                    gender = gender,
                    breed = breed.trim().takeIf { it.isNotEmpty() },
                    buyingPrice = priceValue ?: 0.0,
                    dob = dob.trim().takeIf { it.isNotEmpty() },
                    quantity = quantityValue ?: 1,
                ),
            )
        },
    ) {
        Field(tagId, { tagId = it }, "Tag ID")
        Field(name, { name = it }, "Name")
        Field(species, { species = it }, "Species")
        if (speciesOptions.isNotEmpty()) {
            Text("Common species", color = EzoniColors.MutedText, style = MaterialTheme.typography.bodySmall)
            ChoiceRow(speciesOptions.take(3), species) { species = it }
        }
        Text("Gender", color = EzoniColors.MutedText, style = MaterialTheme.typography.bodySmall)
        ChoiceRow(listOf("Female", "Male", "Mixed"), gender) { gender = it }
        Field(breed, { breed = it }, "Breed (optional)")
        Field(buyingPrice, { buyingPrice = it }, "Buying price (KES)", keyboardType = KeyboardType.Decimal)
        Field(dob, { dob = it }, "Date of birth (YYYY-MM-DD, optional)")
        Field(quantity, { quantity = it }, "Quantity", keyboardType = KeyboardType.Number)
    }
}

@Composable
private fun AnimalActionDialog(
    animal: Animal,
    onDismiss: () -> Unit,
    onStatus: (String) -> Unit,
    onSell: (Int, Double, String) -> Unit,
) {
    var quantity by remember { mutableStateOf("1") }
    var salePrice by remember { mutableStateOf("") }
    var customer by remember { mutableStateOf("") }
    val qtyValue = quantity.toIntOrNull()
    val priceValue = salePrice.toDoubleOrNull()
    val canSell = qtyValue != null && qtyValue >= 1 && qtyValue <= animal.quantity &&
        priceValue != null && priceValue >= 0

    AlertDialog(
        onDismissRequest = onDismiss,
        containerColor = EzoniColors.Surface,
        title = { Text("${animal.tagId} · ${animal.name}", color = EzoniColors.Text) },
        text = {
            Column(
                modifier = Modifier.verticalScroll(rememberScrollState()),
                verticalArrangement = Arrangement.spacedBy(10.dp),
            ) {
                Text(
                    "${animal.species} · ${animal.gender} · ${animal.quantity} head available",
                    color = EzoniColors.MutedText,
                    style = MaterialTheme.typography.bodySmall,
                )
                Text("Update status", color = EzoniColors.Text, fontWeight = FontWeight.SemiBold)
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    listOf("Active", "Sick", "Deceased").forEach { status ->
                        OutlinedButton(
                            onClick = { onStatus(status) },
                            enabled = !animal.status.equals(status, ignoreCase = true),
                            modifier = Modifier.weight(1f),
                            contentPadding = PaddingValues(horizontal = 6.dp, vertical = 8.dp),
                        ) { Text(status, style = MaterialTheme.typography.bodySmall) }
                    }
                }
                Spacer(Modifier.height(4.dp))
                Text("Record a sale", color = EzoniColors.Text, fontWeight = FontWeight.SemiBold)
                Field(quantity, { quantity = it }, "Quantity", keyboardType = KeyboardType.Number)
                Field(salePrice, { salePrice = it }, "Total sale price (KES)", keyboardType = KeyboardType.Decimal)
                Field(customer, { customer = it }, "Customer (optional)")
                Button(
                    onClick = { onSell(qtyValue ?: 1, priceValue ?: 0.0, customer.trim()) },
                    enabled = canSell,
                    colors = ButtonDefaults.buttonColors(
                        containerColor = EzoniColors.Leaf,
                        contentColor = EzoniColors.Background,
                    ),
                    shape = RoundedCornerShape(10.dp),
                    modifier = Modifier.fillMaxWidth(),
                ) { Text("Sell", fontWeight = FontWeight.Bold) }
            }
        },
        confirmButton = {},
        dismissButton = {
            TextButton(onClick = onDismiss) { Text("Close", color = EzoniColors.MutedText) }
        },
    )
}

@Composable
private fun AddStockDialog(
    categoryOptions: List<String>,
    unitOptions: List<String>,
    onDismiss: () -> Unit,
    onSubmit: (StockForm) -> Unit,
) {
    var name by remember { mutableStateOf("") }
    var unit by remember { mutableStateOf(unitOptions.firstOrNull().orEmpty()) }
    var category by remember { mutableStateOf(categoryOptions.firstOrNull().orEmpty()) }
    var quantity by remember { mutableStateOf("") }
    var unitCost by remember { mutableStateOf("") }
    var minThreshold by remember { mutableStateOf("10") }

    val qtyValue = quantity.toDoubleOrNull()
    val costValue = unitCost.toDoubleOrNull()
    val minValue = minThreshold.toIntOrNull()
    val valid = name.isNotBlank() && unit.isNotBlank() && category.isNotBlank() &&
        qtyValue != null && qtyValue > 0 &&
        (unitCost.isBlank() || (costValue != null && costValue >= 0)) &&
        minValue != null && minValue >= 0

    DialogShell(
        title = "Add stock item",
        onDismiss = onDismiss,
        confirmLabel = "Save",
        confirmEnabled = valid,
        onConfirm = {
            onSubmit(
                StockForm(
                    name = name.trim(),
                    unit = unit.trim(),
                    category = category.trim(),
                    quantity = qtyValue ?: 0.0,
                    unitCost = costValue ?: 0.0,
                    minThreshold = minValue ?: 10,
                ),
            )
        },
    ) {
        Field(name, { name = it }, "Name")
        Field(unit, { unit = it }, "Unit (e.g. kg, bag)")
        if (unitOptions.isNotEmpty()) {
            ChoiceRow(unitOptions.take(3), unit) { unit = it }
        }
        Field(category, { category = it }, "Category")
        if (categoryOptions.isNotEmpty()) {
            ChoiceRow(categoryOptions.take(3), category) { category = it }
        }
        Field(quantity, { quantity = it }, "Opening quantity", keyboardType = KeyboardType.Decimal)
        Field(unitCost, { unitCost = it }, "Unit cost (KES, optional)", keyboardType = KeyboardType.Decimal)
        Field(minThreshold, { minThreshold = it }, "Minimum threshold", keyboardType = KeyboardType.Number)
    }
}

@Composable
private fun StockActionDialog(
    item: StockItem,
    onDismiss: () -> Unit,
    onRestock: (Double, String, Double) -> Unit,
    onUse: (Double) -> Unit,
) {
    var restockMode by remember { mutableStateOf(true) }
    var quantity by remember { mutableStateOf("") }
    var sourceType by remember { mutableStateOf("purchase") }
    var unitCost by remember { mutableStateOf("") }
    val qtyValue = quantity.toDoubleOrNull()
    val costValue = unitCost.toDoubleOrNull()
    val costOk = unitCost.isBlank() || (costValue != null && costValue >= 0)
    val canRestock = qtyValue != null && qtyValue > 0 && costOk
    val canUse = qtyValue != null && qtyValue > 0 && qtyValue <= item.quantity

    AlertDialog(
        onDismissRequest = onDismiss,
        containerColor = EzoniColors.Surface,
        title = { Text("${item.name} · ${formatQty(item.quantity)} ${item.unit}", color = EzoniColors.Text) },
        text = {
            Column(
                modifier = Modifier.verticalScroll(rememberScrollState()),
                verticalArrangement = Arrangement.spacedBy(10.dp),
            ) {
                ChoiceRow(listOf("Restock", "Use"), if (restockMode) "Restock" else "Use") { label -> restockMode = label == "Restock" }
                Field(quantity, { quantity = it }, "Quantity (${item.unit})", keyboardType = KeyboardType.Decimal)
                if (restockMode) {
                    Text("Source", color = EzoniColors.MutedText, style = MaterialTheme.typography.bodySmall)
                    ChoiceRow(listOf("purchase", "harvest"), sourceType) { sourceType = it }
                    Field(
                        unitCost,
                        { unitCost = it },
                        if (sourceType == "harvest") "Total harvest cost (KES, optional)" else "Unit cost (KES, optional)",
                        keyboardType = KeyboardType.Decimal,
                    )
                } else {
                    Text(
                        "Available: ${formatQty(item.quantity)} ${item.unit}",
                        color = EzoniColors.MutedText,
                        style = MaterialTheme.typography.bodySmall,
                    )
                }
                Button(
                    onClick = {
                        if (restockMode) {
                            onRestock(qtyValue ?: 0.0, sourceType, costValue ?: 0.0)
                        } else {
                            onUse(qtyValue ?: 0.0)
                        }
                    },
                    enabled = if (restockMode) canRestock else canUse,
                    colors = ButtonDefaults.buttonColors(
                        containerColor = EzoniColors.Leaf,
                        contentColor = EzoniColors.Background,
                    ),
                    shape = RoundedCornerShape(10.dp),
                    modifier = Modifier.fillMaxWidth(),
                ) { Text(if (restockMode) "Add stock" else "Record use", fontWeight = FontWeight.Bold) }
            }
        },
        confirmButton = {},
        dismissButton = {
            TextButton(onClick = onDismiss) { Text("Close", color = EzoniColors.MutedText) }
        },
    )
}

@Composable
private fun AddProduceDialog(
    categoryOptions: List<String>,
    unitOptions: List<String>,
    onDismiss: () -> Unit,
    onSubmit: (ProduceForm) -> Unit,
) {
    var name by remember { mutableStateOf("") }
    var unit by remember { mutableStateOf(unitOptions.firstOrNull().orEmpty()) }
    var category by remember { mutableStateOf(categoryOptions.firstOrNull().orEmpty()) }
    var minThreshold by remember { mutableStateOf("10") }
    val minValue = minThreshold.toIntOrNull()
    val valid = name.isNotBlank() && unit.isNotBlank() && category.isNotBlank() &&
        minValue != null && minValue >= 0

    DialogShell(
        title = "Add produce",
        onDismiss = onDismiss,
        confirmLabel = "Save",
        confirmEnabled = valid,
        onConfirm = {
            onSubmit(
                ProduceForm(
                    name = name.trim(),
                    unit = unit.trim(),
                    category = category.trim(),
                    minThreshold = minValue ?: 10,
                ),
            )
        },
    ) {
        Field(name, { name = it }, "Name")
        Field(unit, { unit = it }, "Unit (e.g. bunch, kg)")
        if (unitOptions.isNotEmpty()) {
            ChoiceRow(unitOptions.take(3), unit) { unit = it }
        }
        Field(category, { category = it }, "Category")
        if (categoryOptions.isNotEmpty()) {
            ChoiceRow(categoryOptions.take(3), category) { category = it }
        }
        Field(minThreshold, { minThreshold = it }, "Minimum threshold", keyboardType = KeyboardType.Number)
        Text(
            "New produce starts at 0 and is harvested in afterwards.",
            color = EzoniColors.MutedText,
            style = MaterialTheme.typography.bodySmall,
        )
    }
}

@Composable
private fun ProduceActionDialog(
    item: ProduceItem,
    onDismiss: () -> Unit,
    onHarvest: (Double) -> Unit,
    onSell: (Double, Double, String) -> Unit,
) {
    var mode by remember { mutableStateOf("Sell") }
    var quantity by remember { mutableStateOf("") }
    var price by remember { mutableStateOf("") }
    var customer by remember { mutableStateOf("") }
    val qtyValue = quantity.toDoubleOrNull()
    val priceValue = price.toDoubleOrNull()
    val canHarvest = qtyValue != null && qtyValue > 0
    val canSell = qtyValue != null && qtyValue > 0 && qtyValue <= item.quantity &&
        priceValue != null && priceValue >= 0

    AlertDialog(
        onDismissRequest = onDismiss,
        containerColor = EzoniColors.Surface,
        title = { Text("${item.name} · ${formatQty(item.quantity)} ${item.unit}", color = EzoniColors.Text) },
        text = {
            Column(
                modifier = Modifier.verticalScroll(rememberScrollState()),
                verticalArrangement = Arrangement.spacedBy(10.dp),
            ) {
                ChoiceRow(listOf("Harvest", "Sell"), mode) { mode = it }
                Field(quantity, { quantity = it }, "Quantity (${item.unit})", keyboardType = KeyboardType.Decimal)
                if (mode == "Sell") {
                    Field(price, { price = it }, "Price per unit (KES)", keyboardType = KeyboardType.Decimal)
                    Field(customer, { customer = it }, "Customer (optional)")
                }
                Button(
                    onClick = {
                        if (mode == "Harvest") {
                            onHarvest(qtyValue ?: 0.0)
                        } else {
                            onSell(qtyValue ?: 0.0, priceValue ?: 0.0, customer.trim())
                        }
                    },
                    enabled = if (mode == "Harvest") canHarvest else canSell,
                    colors = ButtonDefaults.buttonColors(
                        containerColor = EzoniColors.Leaf,
                        contentColor = EzoniColors.Background,
                    ),
                    shape = RoundedCornerShape(10.dp),
                    modifier = Modifier.fillMaxWidth(),
                ) { Text(if (mode == "Harvest") "Add harvest" else "Sell", fontWeight = FontWeight.Bold) }
            }
        },
        confirmButton = {},
        dismissButton = {
            TextButton(onClick = onDismiss) { Text("Close", color = EzoniColors.MutedText) }
        },
    )
}
