// Fakes of the data layer and test data for unit tests of features (architecture 10.2, 10.11).
// Used only as testImplementation (the nails.android.feature convention adds it).
plugins {
    alias(libs.plugins.nails.android.library)
}

android {
    namespace = "ua.nails.core.testing"
}

dependencies {
    api(project(":core:data"))
    api(libs.junit)
    api(libs.kotlinx.coroutines.test)
}
