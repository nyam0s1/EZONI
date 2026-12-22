package com.nyam0s1.ezoni

import android.os.Bundle
import androidx.activity.ComponentActivity
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import com.nyam0s1.ezoni.data.FarmStore
import com.nyam0s1.ezoni.ui.farm.FarmApp
import com.nyam0s1.ezoni.ui.farm.LoginScreen
import com.nyam0s1.ezoni.ui.theme.EzoniTheme

class MainActivity : ComponentActivity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        enableEdgeToEdge()
        val store = (application as EzoniApplication).store
        setContent {
            EzoniTheme {
                EzoniRoot(store)
            }
        }
    }
}

@Composable
private fun EzoniRoot(store: FarmStore) {
    val snapshot by store.snapshot.collectAsState()
    val syncState by store.syncState.collectAsState()
    var showWeb by rememberSaveable { mutableStateOf(false) }

    LaunchedEffect(store) { store.start() }

    when {
        showWeb -> EzoniWebApp(
            baseUrl = BuildConfig.EZONI_WEB_BASE_URL,
            onClose = { showWeb = false },
        )
        snapshot.account == null -> LoginScreen(
            store = store,
            syncState = syncState,
            onOpenWebsite = { showWeb = true },
        )
        else -> FarmApp(
            store = store,
            snapshot = snapshot,
            syncState = syncState,
            onOpenWebsite = { showWeb = true },
        )
    }
}
