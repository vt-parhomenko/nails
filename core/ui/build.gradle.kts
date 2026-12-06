// Shared composables and screen contracts (architecture 10.2): error texts, offline banner, solo/studio
// (TenantUi), navigation contract, "Оновіть застосунок". Later: agent card renderer, date/time pickers, slot grid.
plugins {
    alias(libs.plugins.nails.android.library)
    alias(libs.plugins.nails.android.compose)
    // Navigation keys shared by features (`navigation`) are @Serializable.
    alias(libs.plugins.kotlin.serialization)
}

android {
    namespace = "ua.nails.core.ui"
}

dependencies {
    api(project(":core:model"))
    api(project(":core:network"))
    api(project(":core:designsystem"))
    api(libs.androidx.navigation3.runtime)
    // Scenes for a bottom sheet and a full-screen dialog over the stack («Поділитись», plan 1.4.10).
    implementation(libs.androidx.navigation3.ui)

    testImplementation(libs.robolectric)
    testImplementation(libs.androidx.test.core)
    testImplementation(libs.androidx.compose.ui.test.junit4)
    debugImplementation(libs.androidx.compose.ui.test.manifest)
}
