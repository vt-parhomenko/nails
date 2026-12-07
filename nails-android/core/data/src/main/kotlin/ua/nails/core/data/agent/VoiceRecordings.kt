package ua.nails.core.data.agent

import android.content.Context
import dagger.hilt.android.qualifiers.ApplicationContext
import java.io.File
import java.time.Duration
import java.time.Instant
import java.util.UUID
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Voice commands recorded on the device (architecture 10.5): M4A files in the app's own cache, never in shared
 * storage. A recording that the server has taken is deleted at once; one that could not be sent stays [KEEP] for
 * «Повторити», then it is deleted. Sign-out deletes all of them ([ua.nails.core.data.AccountDataCleaner]).
 */
interface VoiceRecordings {
    /** A new empty file for the recorder. */
    fun newFile(): File

    /** Deletes the file of a recording; a file outside the directory is left alone. */
    fun delete(file: File)

    /** Whether the recording is still kept for «Повторити». */
    fun isKept(file: File, now: Instant): Boolean

    /** Deletes recordings older than [KEEP]. */
    fun purgeExpired(now: Instant)

    fun clear()

    companion object {
        /** How long a recording that could not be sent is kept on the device. */
        val KEEP: Duration = Duration.ofMinutes(10)
    }
}

@Singleton
internal class CacheVoiceRecordings @Inject constructor(
    @ApplicationContext private val context: Context,
) : VoiceRecordings {
    private val directory: File get() = File(context.cacheDir, DIRECTORY).apply { mkdirs() }

    override fun newFile(): File = File(directory, "${UUID.randomUUID()}.m4a")

    override fun delete(file: File) {
        if (file.parentFile?.canonicalPath == directory.canonicalPath) file.delete()
    }

    override fun isKept(file: File, now: Instant): Boolean =
        file.isFile && Instant.ofEpochMilli(file.lastModified()).plus(VoiceRecordings.KEEP).isAfter(now)

    override fun purgeExpired(now: Instant) {
        directory.listFiles()?.filterNot { isKept(it, now) }?.forEach { it.delete() }
    }

    override fun clear() {
        directory.listFiles()?.forEach { it.delete() }
    }

    private companion object {
        const val DIRECTORY = "voice"
    }
}
