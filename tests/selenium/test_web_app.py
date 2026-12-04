import time
import unittest
from selenium import webdriver
from selenium.webdriver.chrome.options import Options
from selenium.webdriver.common.by import By
from selenium.webdriver.support.ui import WebDriverWait
from selenium.webdriver.support import expected_conditions as EC


class TourCompanionWebTest(unittest.TestCase):
    BASE_URL = "http://localhost/tourcompanion/"

    def setUp(self):
        opts = Options()
        opts.add_argument("--headless=new")
        opts.add_argument("--no-sandbox")
        opts.add_argument("--disable-dev-shm-usage")
        self.driver = webdriver.Chrome(options=opts)
        self.wait = WebDriverWait(self.driver, 10)

    def tearDown(self):
        self.driver.quit()

    def test_01_app_loads_and_renders_root(self):
        self.driver.get(self.BASE_URL)
        root = self.wait.until(EC.presence_of_element_located((By.ID, "root")))
        self.assertTrue(root.is_displayed())
        body_text = self.driver.find_element(By.TAG_NAME, "body").text
        self.assertTrue(
            "TourCompanion" in body_text or "Sign in" in body_text or "Semmozhi" in body_text,
            f"Unexpected page text: {body_text[:200]}"
        )

    def test_02_login_or_navigate_explore_and_settings(self):
        self.driver.get(self.BASE_URL + "#/explore")
        time.sleep(1)
        body_text = self.driver.find_element(By.TAG_NAME, "body").text
        self.assertTrue(len(body_text.strip()) > 0)


if __name__ == "__main__":
    unittest.main(verbosity=2)
