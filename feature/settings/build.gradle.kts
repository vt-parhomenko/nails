// "Ще" tab: settings, profile, landing, "Поділитись", Telegram bot, incidents (architecture 10.2, 10.4).
// Now: the tab root, «Налаштування» (appearance, 1.4.12) and «Поділитись» (1.4.10); profile and landing — 1.4.5.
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
}
