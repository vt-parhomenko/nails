import org.gradle.api.Plugin
import org.gradle.api.Project
import org.gradle.kotlin.dsl.dependencies
import ua.nails.buildlogic.lib
import ua.nails.buildlogic.libs
import ua.nails.buildlogic.pluginId

class AndroidHiltConventionPlugin : Plugin<Project> {
    override fun apply(target: Project) = with(target) {
        pluginManager.apply(libs.pluginId("ksp"))
        pluginManager.apply(libs.pluginId("hilt"))
        dependencies {
            "implementation"(libs.lib("hilt-android"))
            "ksp"(libs.lib("hilt-compiler"))
            // Dagger 2.61 + Kotlin 2.5.0 workaround, see spike 1.1.S3 and the version catalog.
            "ksp"(libs.lib("kotlin-metadata-jvm"))
        }
    }
}
