package ua.nails.feature.agent

import java.io.File
import java.nio.file.Files

/** A microphone without a microphone: files in a temporary directory, [available] = false — a busy microphone. */
internal class FakeVoiceRecorder : VoiceRecorder {
    var available = true
    var level = 0.5f

    /** null — nothing usable recorded (stopped right after the start). */
    var recordsAudio = true
    var started = 0
        private set
    var cancelled = 0
        private set
    val stopped = mutableListOf<File>()
    var isRecording = false
        private set

    private val directory: File = Files.createTempDirectory("voice").toFile()

    override fun start(): Boolean {
        if (!available) return false
        started++
        isRecording = true
        return true
    }

    override fun level(): Float = level

    override fun stop(): File? {
        if (!isRecording) return null
        isRecording = false
        if (!recordsAudio) return null
        return File(directory, "command-$started.m4a").apply { writeBytes(byteArrayOf(0, 0, 0, 24)) }.also { stopped += it }
    }

    override fun cancel() {
        if (isRecording) cancelled++
        isRecording = false
    }
}

internal class FakeMicPermission(var granted: Boolean = true) : MicPermission {
    override fun granted(): Boolean = granted
}
