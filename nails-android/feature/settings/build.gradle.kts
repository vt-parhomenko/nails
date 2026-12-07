// "Ще" tab: settings, profile, landing, "Поділитись", Telegram bot, incidents (architecture 10.2, 10.4).
// The tab root, «Налаштування» (appearance 1.4.12; voice, notifications, credits 1.4.5), «Поділитись» (1.4.10),
// «Профіль», «Лендінг» and the portfolio (1.4.5).
plugins {
    alias(libs.plugins.nails.android.feature)
    alias(libs.plugins.kotlin.serialization)
}

android {
    namespace = "ua.nails.feature.settings"
}

dependencies {
    // QR code of «Поділитись», made on the device so that it works offline (architecture 10.10).
    implementation(libs.zxing.core)
    // The system photo picker for the landing and the portfolio (no storage permission).
    implementation(libs.androidx.activity.compose)
    // Photos of the landing and the portfolio from their public addresses (no token goes there).
    implementation(libs.coil.compose)
    implementation(libs.coil.network.okhttp)
    // Coil asks for OkHttp 4.12; the app runs OkHttp 5.5.1 (architecture 2.4), so compile against the same one.
    implementation(platform(libs.okhttp.bom))
}
