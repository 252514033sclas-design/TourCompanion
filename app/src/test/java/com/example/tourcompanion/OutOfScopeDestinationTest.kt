package com.example.tourcompanion

import android.content.Context
import android.content.ContextWrapper
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

class OutOfScopeDestinationTest {

    private lateinit var repository: AnswerRepository

    private class TestContext : ContextWrapper(null) {
        override fun getApplicationContext(): Context = this
    }

    @Before
    fun setUp() {
        val context = TestContext()
        QueryProcessor.clearSessionDestination()
        repository = AnswerRepository(
            context = context,
            local = QueryProcessor(context),
            remote = AiAnswerClient("")
        )
    }

    @Test
    fun testOutOfScopeDestinationsHandledClearly() = runBlocking {
        val outOfScopeQueries = mapOf(
            "I want to travel to Ooty" to "Ooty",
            "I want to go to Coimbatore" to "Coimbatore",
            "How can I reach Bengaluru?" to "Bengaluru",
            "Tell me about Madurai" to "Madurai",
            "Trip to Pondicherry" to "Pondicherry"
        )

        for ((query, expectedPlace) in outOfScopeQueries) {
            val answer = repository.answer(query)
            assertNotNull("Answer should not be null for '$query'", answer)
            assertEquals("Source should be LOCAL for out-of-scope '$query'", AnswerRepository.Source.LOCAL, answer.source)

            val text = answer.text
            assertTrue("Answer should state unverified for '$expectedPlace'",
                text.contains("don't have verified information about $expectedPlace", ignoreCase = true) ||
                text.contains("verified Chennai destination", ignoreCase = true) ||
                text.contains("could not find a verified", ignoreCase = true)
            )
            assertTrue("Answer should offer Chennai information for '$query'",
                text.contains("Chennai", ignoreCase = true)
            )
        }
    }

    @Test
    fun testExistingChennaiDestinationsPreserved() = runBlocking {
        val chennaiQueries = listOf(
            "Tell me about Marina Beach",
            "How do I get to Marina Beach?",
            "Which transport should I take to Valluvar Kottam?",
            "How can I reach Vandalur Zoo?",
            "Poonamallee to Broadway"
        )

        for (query in chennaiQueries) {
            val answer = repository.answer(query)
            assertNotNull("Answer should not be null for '$query'", answer)
            assertFalse("Chennai query '$query' must NOT be classified as out-of-scope",
                answer.text.contains("don't have verified information about Marina Beach", ignoreCase = true)
            )
            assertTrue("Chennai query '$query' should have non-empty answer", answer.text.isNotBlank())
        }
    }

    @Test
    fun testSmallTalkNotClassifiedAsOutOfScope() = runBlocking {
        val smallTalkQueries = listOf("Hi", "Ok", "Saptingala")

        for (query in smallTalkQueries) {
            val answer = repository.answer(query)
            assertEquals("SmallTalk query '$query' must return Source.SMALL_TALK",
                AnswerRepository.Source.SMALL_TALK, answer.source)
        }
    }

    @Test
    fun testGibberishDoesNotProduceFakeDestinationResponse() = runBlocking {
        val gibberish = "asdfghjk qwerty 12345"
        val answer = repository.answer(gibberish)

        assertFalse("Gibberish must NOT produce out-of-scope destination message",
            answer.text.contains("don't have verified information about", ignoreCase = true)
        )
    }
}
