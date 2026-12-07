package ua.nails.core.model

import java.util.UUID
import kotlin.random.Random

/**
 * UUID version 7 (RFC 9562): 48 bits of Unix milliseconds, then random bits. `client_turn_id` of an agent command
 * (architecture 8.5.1) — ids of one device sort by time, like the server's own UUIDv7. Only unique, not secret: the
 * server pairs it with the user (`UNIQUE (user_id, client_turn_id)`).
 */
object Uuid7 {
    fun next(nowMillis: Long = System.currentTimeMillis(), random: Random = Random.Default): UUID {
        val randA = random.nextInt(1 shl 12).toLong()
        val msb = (nowMillis and 0xFFFF_FFFF_FFFFL shl 16) or (0x7L shl 12) or randA
        val lsb = (random.nextLong() and 0x3FFF_FFFF_FFFF_FFFFL) or Long.MIN_VALUE
        return UUID(msb, lsb)
    }
}
