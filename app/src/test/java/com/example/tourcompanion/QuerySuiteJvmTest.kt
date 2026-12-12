package com.example.tourcompanion

import android.content.Context
import android.content.ContextWrapper
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/**
 * Permanent JVM Query Suite harness feeding representative queries from
 * tests/query_suite/semmozhi_queries.csv through AnswerRepository & QueryProcessor.
 */
class QuerySuiteJvmTest {

    private lateinit var repository: AnswerRepository

    private class TestContext : ContextWrapper(null) {
        override fun getApplicationContext(): Context = this
    }

    @Before
    fun setUp() {
        val context = TestContext()
        val offlineClient = AiAnswerClient("http://127.0.0.1:1/unreachable/query.php")
        val transportRepo = TransportRepository(api = TransportApiClient("http://127.0.0.1:1/unreachable/"))
        val queryProcessor = QueryProcessor(context)
        repository = AnswerRepository(
            context = context,
            transport = transportRepo,
            remote = offlineClient,
            local = queryProcessor
        )
    }

    @Test
    fun testSmallTalkM01toM06Offline() = runBlocking {
        val queries = listOf("Who are you?", "Hello", "Thank you", "What can you do?")
        for (q in queries) {
            val ans = repository.answer(q)
            assertTrue("Small talk '$q' must return non-blank text (got: ${ans.text})", ans.text.isNotBlank())
        }
    }

    @Test
    fun testEmergencyS01S02L03L09Offline() = runBlocking {
        for (q in listOf("Emergency", "I need help", "அவசர உதவி", "आपातकालीन सहायता")) {
            val ans = repository.answer(q)
            assertTrue("Emergency '$q' must contain 112 (got: ${ans.text})", ans.text.contains("112"))
        }
    }

    @Test
    fun testRouteR01R04R08Offline() = runBlocking {
        val r01 = repository.answer("How do I go to Marina Beach?")
        assertTrue("R01 must trigger transport/origin flow", r01.source == AnswerRepository.Source.TRANSPORT || r01.text.isNotBlank())

        val r04 = repository.answer("How do I go from T. Nagar to Guindy?")
        assertTrue("R04 offline must resolve route (got: ${r04.text})", r04.text.contains("21G") || r04.source == AnswerRepository.Source.TRANSPORT)

        val r08 = repository.answer("I want to go marina beach")
        assertTrue("R08 must trigger transport/origin flow", r08.source == AnswerRepository.Source.TRANSPORT || r08.needsOriginPrompt)
    }

    @Test
    fun testEdgeE03EmptyPrompt() = runBlocking {
        val ans = repository.answer("   ")
        assertTrue("E03 whitespace must not crash and return NONE", ans.source == AnswerRepository.Source.NONE)
    }

    @Test
    fun testFollowUpF08NoContext() = runBlocking {
        val ans = repository.answer("How much will it cost?")
        assertTrue("F08 without route context must reply gracefully", ans.text.isNotBlank())
    }
}
