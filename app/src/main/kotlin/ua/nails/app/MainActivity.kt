package ua.nails.app

import android.content.ActivityNotFoundException
import android.content.Intent
import android.os.Bundle
import androidx.activity.ComponentActivity
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
import androidx.core.net.toUri
import dagger.hilt.android.AndroidEntryPoint
import ua.nails.core.designsystem.theme.NailsTheme

@AndroidEntryPoint
class MainActivity : ComponentActivity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        // targetSdk 35+ forces edge-to-edge (architecture 10.1); Scaffold handles the insets.
        enableEdgeToEdge()
        super.onCreate(savedInstanceState)
        setContent {
            NailsTheme {
                NailsApp(onUpdateApp = ::openStorePage)
            }
        }
    }

    /** The app's page in Google Play (the store app if installed, otherwise the browser). */
    private fun openStorePage() {
        val id = BuildConfig.STORE_PACKAGE
        try {
            startActivity(Intent(Intent.ACTION_VIEW, "market://details?id=$id".toUri()))
        } catch (_: ActivityNotFoundException) {
            startActivity(Intent(Intent.ACTION_VIEW, "https://play.google.com/store/apps/details?id=$id".toUri()))
        }
    }
}
