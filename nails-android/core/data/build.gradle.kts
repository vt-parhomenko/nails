plugins {
    alias(libs.plugins.nails.android.library)
    alias(libs.plugins.nails.android.hilt)
}

android {
    namespace = "ua.nails.core.data"
}

dependencies {
    api(project(":core:model"))
    api(project(":core:network"))
    implementation(project(":core:datastore"))
    implementation(project(":core:database"))
    implementation(libs.kotlinx.coroutines.core)
    // ProcessLifecycleOwner: "the app came to the foreground" for RefreshCoordinator (architecture 10.7).
    implementation(libs.androidx.lifecycle.process)

    testImplementation(libs.turbine)
    testImplementation(libs.robolectric)
    testImplementation(libs.androidx.test.core)
    // In-memory database for repository tests.
    testImplementation(libs.androidx.room3.runtime)
}
