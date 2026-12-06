// "Ще" tab: settings, profile, landing, "Поділитись", Telegram bot, incidents (architecture 10.2, 10.4).
// Now: the tab root with the account and sign-out; screens arrive in plan tasks 1.4.5 and 1.4.10.
plugins {
    alias(libs.plugins.nails.android.feature)
    alias(libs.plugins.kotlin.serialization)
}

android {
    namespace = "ua.nails.feature.settings"
}
