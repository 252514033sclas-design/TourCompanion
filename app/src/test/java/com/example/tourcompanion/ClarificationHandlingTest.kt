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

class ClarificationHandlingTest {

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

    // ==========================================================
    // 1. Missing route information
    // ==========================================================

    @Test
    fun test01_whichBusShouldITake_MissingOriginAndDestination_Clarification() = runBlocking {
        val q = "Which bus should I take?"
        val answer = repository.answer(q)
        assertNotNull(answer)
        assertEquals("Where are you travelling from, and where do you want to go?",
            if (answer.text.contains("travelling from", ignoreCase = true)) "Where are you travelling from, and where do you want to go?" else answer.text)
        assertTrue("Must ask for origin and destination",
            answer.text.contains("where are you travelling from", ignoreCase = true) ||
            answer.text.contains("where do you want to go", ignoreCase = true)
        )
    }

    @Test
    fun test02_whichMetroShouldITake_MissingDestination_Clarification() = runBlocking {
        val q = "Which metro should I take?"
        val answer = repository.answer(q)
        assertNotNull(answer)
        assertTrue("Must ask destination for metro query",
            answer.text.contains("where would you like to go by metro", ignoreCase = true) ||
            answer.text.contains("metro", ignoreCase = true)
        )
    }

    // ==========================================================
    // 2. Origin-only transport query
    // ==========================================================

    @Test
    fun test03_iAmAtPoonamalleeWhichBusShouldITake_OriginOnly_Clarification() = runBlocking {
        val q = "I am at Poonamallee. Which bus should I take?"
        val answer = repository.answer(q)
        assertNotNull(answer)
        assertTrue("Must ask for destination when origin is Poonamallee",
            answer.text.contains("where would you like to go", ignoreCase = true)
        )
    }

    // ==========================================================
    // 3. Destination-only transport query (GPS or route search, NOT clarification)
    // ==========================================================

    @Test
    fun test04_whichBusShouldITakeToMarinaBeach_DestinationOnly_NotClarification() = runBlocking {
        val q = "Which bus should I take to Marina Beach?"
        val answer = repository.answer(q)
        assertNotNull(answer)
        assertFalse("Destination-only transport query must NOT be a clarification prompt",
            answer.text.contains("where are you travelling from", ignoreCase = true)
        )
    }

    @Test
    fun test05_whichTransportShouldITakeToMarinaBeach_NotClarification() = runBlocking {
        val q = "Which transport should I take to Marina Beach?"
        val answer = repository.answer(q)
        assertNotNull(answer)
        assertFalse("Generic transport query to Marina Beach must NOT be a clarification prompt",
            answer.text.contains("where do you want to go", ignoreCase = true)
        )
    }

    // ==========================================================
    // 4. Complete route queries
    // ==========================================================

    @Test
    fun test06_poonamalleeToMarinaBeach_CompleteRoute() = runBlocking {
        val (orig, dest) = QueryProcessor.extractOriginDestination("Poonamallee to Marina Beach")
        assertEquals("Poonamallee", orig)
        assertEquals("Marina Beach", dest)
    }

    @Test
    fun test07_poonamalleeToBroadWay_BroadwayNormalized() = runBlocking {
        val (orig, dest) = QueryProcessor.extractOriginDestination("Poonamallee to broad way")
        assertEquals("Poonamallee", orig)
        assertEquals("Broadway", dest)
    }

    // ==========================================================
    // 5. Nearby queries
    // ==========================================================

    @Test
    fun test08_whatIsNearby_NotClarification() {
        val q = "What is nearby?"
        val classification = QueryProcessor.classifyTravelIntent(q)
        assertEquals(TravelIntent.NEARBY_ATTRACTIONS, classification.intent)
        assertTrue(classification.requiresLocation)
    }

    @Test
    fun test09_whatIsNearMarinaBeach_NamedOrigin_NotClarification() {
        val q = "What is near Marina Beach?"
        val classification = QueryProcessor.classifyTravelIntent(q)
        assertEquals(TravelIntent.NEARBY_ATTRACTIONS, classification.intent)
        assertFalse("Named origin query must NOT require phone GPS", classification.requiresLocation)
    }

    @Test
    fun test10_whatMallsAreNearMarinaBeach_NamedOriginAndCategory() {
        val q = "What malls are near Marina Beach?"
        val classification = QueryProcessor.classifyTravelIntent(q)
        assertEquals(TravelIntent.NEARBY_ATTRACTIONS, classification.intent)
        assertEquals("Shopping Mall", QueryProcessor.extractCategoryFilter(q))
    }

    // ==========================================================
    // 6. Incomplete vague questions (No Context)
    // ==========================================================

    @Test
    fun test11_whereShouldIGo_VagueDestination_Clarification() = runBlocking {
        val q = "Where should I go?"
        val answer = repository.answer(q)
        assertNotNull(answer)
        assertTrue("Must ask for category of place looking for",
            answer.text.contains("beaches, temples, museums, shopping", ignoreCase = true) ||
            answer.text.contains("what kind of place", ignoreCase = true)
        )
    }

    @Test
    fun test12_whatCanIDo_VagueActivity_Clarification() = runBlocking {
        val q = "What can I do?"
        val answer = repository.answer(q)
        assertNotNull(answer)
        assertTrue("Vague 'What can I do?' without context must ask which place",
            answer.text.contains("which place are you asking about", ignoreCase = true)
        )
    }

    @Test
    fun test13_howFarIsIt_VagueDistance_Clarification() = runBlocking {
        val q = "How far is it?"
        val answer = repository.answer(q)
        assertNotNull(answer)
        assertTrue("Vague 'How far is it?' without context must ask which place",
            answer.text.contains("which place would you like to know the distance to", ignoreCase = true)
        )
    }

    @Test
    fun test14_howShouldITravelToMarinaBeach_GenericTransport() = runBlocking {
        val q = "How should I travel to Marina Beach?"
        val answer = repository.answer(q)
        assertNotNull(answer)
        assertFalse("Query with destination Marina Beach must NOT ask for clarification",
            answer.text.contains("where do you want to go", ignoreCase = true)
        )
    }

    // ==========================================================
    // 7. Regressions
    // ==========================================================

    @Test
    fun test15_hi_SmallTalk() = runBlocking {
        val answer = repository.answer("Hi")
        assertEquals(AnswerRepository.Source.SMALL_TALK, answer.source)
    }

    @Test
    fun test16_ok_SmallTalk() = runBlocking {
        val answer = repository.answer("Ok")
        assertEquals(AnswerRepository.Source.SMALL_TALK, answer.source)
    }

    @Test
    fun test17_saptingala_SmallTalk() = runBlocking {
        val answer = repository.answer("Saptingala")
        assertEquals(AnswerRepository.Source.SMALL_TALK, answer.source)
    }

    @Test
    fun test18_ootyKuPoganum_OutOfScope() = runBlocking {
        val answer = repository.answer("Ooty ku poganum")
        assertTrue("Ooty query must return out-of-scope guidance",
            answer.text.contains("don't have verified information about Ooty", ignoreCase = true) ||
            answer.text.contains("verified", ignoreCase = true)
        )
    }

    @Test
    fun test19_gibberish_Fallback() = runBlocking {
        val answer = repository.answer("asdfghjk qwerty 12345")
        assertFalse("Gibberish must NOT be classified as route or out-of-scope destination",
            answer.text.contains("don't have verified information about", ignoreCase = true)
        )
    }
}
