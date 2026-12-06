// Fakes of the data layer, test data and the screenshot helper for unit tests of features (architecture 10.2,
// 10.11). Used only as testImplementation (the nails.android.feature convention adds it).
plugins {
    alias(libs.plugins.nails.android.library)
    // ThemeScreenshots: renders screens in every color scheme (plan 1.4.12).
    alias(libs.plugins.nails.android.compose)
}

android {
    namespace = "ua.nails.core.testing"
}

dependencies {
    api(project(":core:data"))
    api(project(":core:designsystem"))
    api(libs.junit)
    api(libs.kotlinx.coroutines.test)
    api(libs.androidx.compose.ui.test.junit4)
}
