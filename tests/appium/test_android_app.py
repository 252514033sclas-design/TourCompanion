import unittest
from appium import webdriver
from appium.options.android import UiAutomator2Options
from appium.webdriver.common.appiumby import AppiumBy
from selenium.webdriver.support.ui import WebDriverWait
from selenium.webdriver.support import expected_conditions as EC


class TourCompanionAndroidTest(unittest.TestCase):
    def setUp(self):
        options = UiAutomator2Options()
        options.platform_name = "Android"
        options.automation_name = "UiAutomator2"
        options.app_package = "com.example.tourcompanion"
        options.app_activity = ".SplashActivity"
        options.no_reset = True
        self.driver = webdriver.Remote("http://127.0.0.1:4723", options=options)
        self.wait = WebDriverWait(self.driver, 15)

    def tearDown(self):
        if hasattr(self, "driver"):
            self.driver.quit()

    def test_01_open_explore_tab(self):
        explore_tab = self.wait.until(
            EC.element_to_be_clickable((AppiumBy.ACCESSIBILITY_ID, "Explore"))
        )
        explore_tab.click()
        title = self.wait.until(
            EC.presence_of_element_located(
                (AppiumBy.ANDROID_UIAUTOMATOR, 'new UiSelector().textContains("Explore Chennai")')
            )
        )
        self.assertTrue(title.is_displayed())

    def test_02_ask_semmozhi_layover_query(self):
        fab = self.wait.until(
            EC.element_to_be_clickable((AppiumBy.ID, "com.example.tourcompanion:id/chatFab"))
        )
        fab.click()
        box = self.wait.until(
            EC.presence_of_element_located((AppiumBy.ID, "com.example.tourcompanion:id/questionInput"))
        )
        box.send_keys("I have 9 hours to board the flight in chennai I am in MGR central what are the place I can visite")
        self.driver.find_element(AppiumBy.ID, "com.example.tourcompanion:id/askSemmozhiButton").click()
        reply = self.wait.until(
            EC.presence_of_element_located(
                (AppiumBy.ANDROID_UIAUTOMATOR, 'new UiSelector().textContains("Ripon Building")')
            )
        )
        self.assertTrue(reply.is_displayed())


if __name__ == "__main__":
    unittest.main(verbosity=2)
