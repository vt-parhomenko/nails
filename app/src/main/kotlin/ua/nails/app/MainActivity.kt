package ua.nails.app

import android.content.ActivityNotFoundException
import android.content.Intent
import android.graphics.Color
import android.os.Bundle
import androidx.activity.ComponentActivity
import androidx.activity.SystemBarStyle
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.core.net.toUri
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import dagger.hilt.android.AndroidEntryPoint
import javax.inject.Inject
import kotlinx.coroutines.flow.MutableStateFlow
import ua.nails.app.navigation.AppLink
import ua.nails.core.data.AppearanceRepository
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.designsystem.theme.isDarkTheme

/**
 * The only activity. `launchMode="singleTop"` (manifest): a start from outside the launcher (a link, push, widget,
 * `am start`) while the app is open reaches this instance in [onNewIntent] instead of stacking a second copy with
 * its own screens and state (found on the device check of 1.4.1).
 */
@AndroidEntryPoint
class MainActivity : ComponentActivity() {
    /** A link from the start intent or a new one; cleared once the tabs opened it. */
    private val pendingLink = MutableStateFlow<AppLink?>(null)

    @Inject
    lateinit var appearances: AppearanceRepository

    override fun onCreate(savedInstanceState: Bundle?) {
        // targetSdk 35+ forces edge-to-edge (architecture 10.1); Scaffold handles the insets.
        enableEdgeToEdge()
        super.onCreate(savedInstanceState)
        // After a configuration change or process death the link was already opened (the back stack is saved).
        if (savedInstanceState == null) pendingLink.value = AppLink.fromIntent(intent)
        setContent {
            val link by pendingLink.collectAsState()
            // Color scheme and light/dark mode chosen on the device (plan 1.4.12): a change recomposes every screen
            // at once. DataStore answers within the first frames; until then the window background shows.
            val appearance by appearances.appearance.collectAsStateWithLifecycle(initialValue = null)
            appearance?.let { chosen ->
                val dark = chosen.themeMode.isDarkTheme()
                SystemBarIcons(dark)
                NailsTheme(colorScheme = chosen.colorScheme, darkTheme = dark) {
                    NailsApp(onUpdateApp = ::openStorePage, pendingLink = link, onLinkOpened = { pendingLink.value = null })
                }
            }
        }
    }

    /**
     * Status and navigation bar icons follow the app's light/dark mode, not only the system's: with the dark theme
     * chosen on a light system they must be light. The bars stay transparent (edge-to-edge, architecture 10.1).
     */
    @Composable
    private fun SystemBarIcons(dark: Boolean) {
        DisposableEffect(dark) {
            val style = SystemBarStyle.auto(Color.TRANSPARENT, Color.TRANSPARENT) { dark }
            enableEdgeToEdge(statusBarStyle = style, navigationBarStyle = style)
            onDispose { }
        }
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        setIntent(intent)
        AppLink.fromIntent(intent)?.let { pendingLink.value = it }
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
