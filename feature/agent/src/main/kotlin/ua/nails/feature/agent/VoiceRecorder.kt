package ua.nails.feature.agent

import android.Manifest
import android.content.Context
import android.content.pm.PackageManager
import android.media.MediaRecorder
import android.os.Build
import android.os.SystemClock
import dagger.Binds
import dagger.Module
import dagger.Provides
import dagger.hilt.InstallIn
import dagger.hilt.android.qualifiers.ApplicationContext
import dagger.hilt.components.SingletonComponent
import java.io.File
import javax.inject.Inject
import kotlin.math.sqrt
import ua.nails.core.data.agent.VoiceRecordings

/**
 * Records a voice command (architecture 8.3, 10.5): AAC in an M4A container, 16 kHz, mono, about 32 kbit/s — a ten
 * second command is about 40 KB. One recording at a time, on the main thread.
 */
interface VoiceRecorder {
    /** Starts a new recording into a new file; false — the microphone could not be opened (busy, no permission). */
    fun start(): Boolean

    /** How loud it is since the previous call, 0..1 (for the level bar). */
    fun level(): Float

    /** Ends the recording: its file, or null when nothing usable was recorded. */
    fun stop(): File?

    /** Ends the recording and deletes it. */
    fun cancel()
}

/** Whether the app may use the microphone (`RECORD_AUDIO`). */
fun interface MicPermission {
    fun granted(): Boolean
}

/** Monotonic milliseconds for the recording timer (`SystemClock.elapsedRealtime`). */
fun interface ElapsedClock {
    fun millis(): Long
}

internal class MediaRecorderVoiceRecorder @Inject constructor(
    @param:ApplicationContext private val context: Context,
    private val recordings: VoiceRecordings,
) : VoiceRecorder {
    private var recorder: MediaRecorder? = null
    private var file: File? = null

    override fun start(): Boolean {
        cancel()
        val target = recordings.newFile()
        val created = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) MediaRecorder(context) else legacyRecorder()
        return try {
            created.apply {
                // MIC, not VOICE_RECOGNITION: some phones record the latter very quietly; the server model needs no raw signal.
                setAudioSource(MediaRecorder.AudioSource.MIC)
                setOutputFormat(MediaRecorder.OutputFormat.MPEG_4)
                setAudioEncoder(MediaRecorder.AudioEncoder.AAC)
                setAudioSamplingRate(SAMPLE_RATE)
                setAudioChannels(1)
                setAudioEncodingBitRate(BIT_RATE)
                setOutputFile(target.absolutePath)
                prepare()
                start()
            }
            recorder = created
            file = target
            true
        } catch (_: Exception) {
            // IllegalStateException, IOException, a busy microphone (RuntimeException from start()).
            created.release()
            target.delete()
            false
        }
    }

    override fun level(): Float {
        val amplitude = try {
            recorder?.maxAmplitude ?: 0
        } catch (_: IllegalStateException) {
            0
        }
        // Speech rarely comes near the maximum: the square root makes quiet speech visible on the bar.
        return sqrt(amplitude.coerceIn(0, MAX_AMPLITUDE).toFloat() / MAX_AMPLITUDE)
    }

    override fun stop(): File? {
        val active = recorder ?: return null
        val target = file
        recorder = null
        file = null
        val finished = try {
            active.stop()
            true
        } catch (_: RuntimeException) {
            // stop() right after start(): no audio was recorded.
            false
        } finally {
            active.release()
        }
        if (!finished || target == null || target.length() == 0L) {
            target?.let(recordings::delete)
            return null
        }
        return target
    }

    override fun cancel() {
        stop()?.let(recordings::delete)
    }

    @Suppress("DEPRECATION")
    private fun legacyRecorder() = MediaRecorder()

    private companion object {
        const val SAMPLE_RATE = 16_000
        const val BIT_RATE = 32_000
        const val MAX_AMPLITUDE = 32_767
    }
}

internal class ContextMicPermission @Inject constructor(
    @param:ApplicationContext private val context: Context,
) : MicPermission {
    override fun granted(): Boolean =
        context.checkSelfPermission(Manifest.permission.RECORD_AUDIO) == PackageManager.PERMISSION_GRANTED
}

@Module
@InstallIn(SingletonComponent::class)
internal interface AgentBindings {
    @Binds
    fun voiceRecorder(impl: MediaRecorderVoiceRecorder): VoiceRecorder

    @Binds
    fun micPermission(impl: ContextMicPermission): MicPermission
}

@Module
@InstallIn(SingletonComponent::class)
internal object AgentModule {
    @Provides
    fun elapsedClock(): ElapsedClock = ElapsedClock { SystemClock.elapsedRealtime() }
}
