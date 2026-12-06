package ua.nails.app

import android.os.Bundle
import androidx.activity.ComponentActivity
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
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
                NailsApp()
            }
        }
    }
}
