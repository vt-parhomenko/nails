import org.gradle.api.Plugin
import org.gradle.api.Project
import org.gradle.kotlin.dsl.dependencies
import org.gradle.kotlin.dsl.project
import ua.nails.buildlogic.lib
import ua.nails.buildlogic.libs

/**
 * Feature module = Android library + Compose + Hilt + the core modules every screen needs (architecture 10.2).
 * Feature modules never depend on each other: cross-feature navigation goes through `Navigator` in `:core:ui`.
 */
class AndroidFeatureConventionPlugin : Plugin<Project> {
    override fun apply(target: Project) = with(target) {
        pluginManager.apply("nails.android.library")
        pluginManager.apply("nails.android.compose")
        pluginManager.apply("nails.android.hilt")
        dependencies {
            "implementation"(project(":core:model"))
            "implementation"(project(":core:data"))
            "implementation"(project(":core:designsystem"))
            "implementation"(project(":core:ui"))
            "implementation"(libs.lib("androidx-lifecycle-runtime-compose"))
            "implementation"(libs.lib("androidx-lifecycle-viewmodel-compose"))
            "implementation"(libs.lib("androidx-hilt-lifecycle-viewmodel-compose"))
            "implementation"(libs.lib("androidx-navigation3-runtime"))

            "testImplementation"(project(":core:testing"))
            "testImplementation"(libs.lib("turbine"))
            "testImplementation"(libs.lib("robolectric"))
            "testImplementation"(libs.lib("androidx-test-core"))
            "testImplementation"(libs.lib("androidx-compose-ui-test-junit4"))
            "debugImplementation"(libs.lib("androidx-compose-ui-test-manifest"))
        }
    }
}
