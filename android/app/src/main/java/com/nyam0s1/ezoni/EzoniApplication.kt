package com.nyam0s1.ezoni

import android.app.Application
import com.nyam0s1.ezoni.data.FarmStore

/** Owns the single app-wide store so state survives activity recreation. */
class EzoniApplication : Application() {
    lateinit var store: FarmStore
        private set

    override fun onCreate() {
        super.onCreate()
        store = FarmStore(this)
    }
}
