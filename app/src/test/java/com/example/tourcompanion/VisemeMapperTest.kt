package com.example.tourcompanion

import org.junit.Assert.assertEquals
import org.junit.Test

class VisemeMapperTest {

    @Test
    fun testEmptyAndPunctuation() {
        assertEquals(VisemeMapper.Viseme.REST, VisemeMapper.map(""))
        assertEquals(VisemeMapper.Viseme.REST, VisemeMapper.map("   "))
        assertEquals(SemmozhiAvatarView.Viseme.REST, VisemeMapper.mapWordToViseme("!?,."))
    }

    @Test
    fun testEnglishPhonetics() {
        // Words starting or ending with M/B/P -> M
        assertEquals(SemmozhiAvatarView.Viseme.M, VisemeMapper.mapWordToViseme("map"))
        assertEquals(SemmozhiAvatarView.Viseme.M, VisemeMapper.mapWordToViseme("beach"))
        assertEquals(SemmozhiAvatarView.Viseme.M, VisemeMapper.mapWordToViseme("help"))

        // O / U / OO -> O
        assertEquals(SemmozhiAvatarView.Viseme.O, VisemeMapper.mapWordToViseme("you"))
        assertEquals(SemmozhiAvatarView.Viseme.O, VisemeMapper.mapWordToViseme("good"))

        // E / I / EE -> E
        assertEquals(SemmozhiAvatarView.Viseme.E, VisemeMapper.mapWordToViseme("see"))
        assertEquals(SemmozhiAvatarView.Viseme.E, VisemeMapper.mapWordToViseme("it"))

        // A / AI / AY -> A
        assertEquals(SemmozhiAvatarView.Viseme.A, VisemeMapper.mapWordToViseme("cat"))
    }

    @Test
    fun testTamilPhonetics() {
        assertEquals(SemmozhiAvatarView.Viseme.A, VisemeMapper.mapWordToViseme("அம்மா", "ta"))
        assertEquals(SemmozhiAvatarView.Viseme.E, VisemeMapper.mapWordToViseme("இல்லை", "ta"))
        assertEquals(SemmozhiAvatarView.Viseme.O, VisemeMapper.mapWordToViseme("உதவி", "ta"))
        assertEquals(SemmozhiAvatarView.Viseme.M, VisemeMapper.mapWordToViseme("மரம்", "ta"))
    }

    @Test
    fun testHindiPhonetics() {
        assertEquals(SemmozhiAvatarView.Viseme.A, VisemeMapper.mapWordToViseme("अकबर", "hi"))
        assertEquals(SemmozhiAvatarView.Viseme.M, VisemeMapper.mapWordToViseme("मदद", "hi"))
        assertEquals(SemmozhiAvatarView.Viseme.O, VisemeMapper.mapWordToViseme("ऊपर", "hi"))
    }
}
