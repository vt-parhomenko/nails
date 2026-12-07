// Home screen widget of the schedule (ТЗ «Віджет на робочий стіл», plan 1.4.11, architecture 10.21): Jetpack Glance,
// data from the calendar cache of «Сьогодні» and «Тиждень», refreshed by WorkManager and on realtime/push signals.
plugins {
    alias(libs.plugins.nails.android.library)
    alias(libs.plugins.nails.android.compose)
    alias(libs.plugins.nails.android.hilt)
}

android {
    namespace = "ua.nails.feature.widget"
}

dependencies {
    implementation(project(":core:model"))
    implementation(project(":core:data"))
    implementation(project(":core:designsystem"))
    implementation(project(":core:ui"))
    implementation(libs.androidx.glance.appwidget)
    // ColorProviders from the app's Material 3 palettes (plan 1.4.12): the widget follows the chosen scheme.
    implementation(libs.androidx.glance.material3)
    implementation(libs.androidx.work.runtime)
    implementation(libs.kotlinx.coroutines.core)

    testImplementation(project(":core:testing"))
    testImplementation(libs.robolectric)
    testImplementation(libs.androidx.test.core)
    testImplementation(libs.androidx.glance.appwidget.testing)
    testImplementation(libs.androidx.work.testing)
}
