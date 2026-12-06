import androidx.room3.gradle.RoomExtension
import org.gradle.api.Plugin
import org.gradle.api.Project
import org.gradle.kotlin.dsl.configure
import org.gradle.kotlin.dsl.dependencies
import ua.nails.buildlogic.lib
import ua.nails.buildlogic.libs
import ua.nails.buildlogic.pluginId

/**
 * Room 3 with KSP and exported schemas in `schemas/`. Verified in spike 1.1.S3; the first module that
 * uses it is `:core:database` (plan task 1.4.1).
 */
class AndroidRoomConventionPlugin : Plugin<Project> {
    override fun apply(target: Project) = with(target) {
        pluginManager.apply(libs.pluginId("ksp"))
        pluginManager.apply(libs.pluginId("room3"))
        extensions.configure<RoomExtension> {
            schemaDirectory(layout.projectDirectory.dir("schemas"))
        }
        dependencies {
            "implementation"(libs.lib("androidx-room3-runtime"))
            "ksp"(libs.lib("androidx-room3-compiler"))
        }
    }
}
