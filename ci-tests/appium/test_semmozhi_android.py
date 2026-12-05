import os
import pathlib
import pytest
from appium import webdriver
from appium.options.android import UiAutomator2Options
from appium.webdriver.common.appiumby import AppiumBy
from selenium.webdriver.support.ui import WebDriverWait
from selenium.webdriver.support import expected_conditions as EC

APPIUM_URL = os.environ.get("APPIUM_SERVER_URL", "http://127.0.0.1:4723")
APK_PATH = os.environ.get("SEMMOZHI_APK_PATH", os.path.abspath("app/build/outputs/apk/debug/app-debug.apk"))
SCREENSHOT_DIR = pathlib.Path("ci-tests/reports/appium/screenshots")
SCREENSHOT_DIR.mkdir(parents=True, exist_ok=True)


@pytest.fixture
def android_driver(request):
    opts = UiAutomator2Options()
    opts.platform_name = "Android"
    opts.automation_name = "UiAutomator2"
    opts.app = APK_PATH
    opts.app_package = "com.example.tourcompanion"
    opts.app_activity = ".SplashActivity"
    opts.auto_grant_permissions = True
    opts.new_command_timeout = 120
    drv = webdriver.Remote(APPIUM_URL, options=opts)
    yield drv
    if hasattr(request.node, "rep_call") and request.node.rep_call.failed:
        safe_name = request.node.name.replace("/", "_")
        drv.save_screenshot(str(SCREENSHOT_DIR / f"{safe_name}.png"))
    drv.quit()


@pytest.hookimpl(hookwrapper=True, tryfirst=True)
def pytest_runtest_makereport(item, call):
    outcome = yield
    rep = outcome.get_result()
    setattr(item, f"rep_{rep.when}", rep)


def dismiss_auth_if_shown(drv):
    try:
        guest_btn = WebDriverWait(drv, 8).until(
            EC.element_to_be_clickable((AppiumBy.ID, "com.example.tourcompanion:id/authGuestButton"))
        )
        guest_btn.click()
    except Exception:
        pass


def test_app_001_cold_launch_home(android_driver, record_property):
    record_property("test_id", "APP-001")
    dismiss_auth_if_shown(android_driver)
    bottom_nav = WebDriverWait(android_driver, 15).until(
        EC.presence_of_element_located((AppiumBy.ID, "com.example.tourcompanion:id/bottomNav"))
    )
    assert bottom_nav.is_displayed()


def test_app_003_bottom_nav_tabs(android_driver, record_property):
    record_property("test_id", "APP-003")
    dismiss_auth_if_shown(android_driver)
    wait = WebDriverWait(android_driver, 10)
    for label in ["Explore", "Safety", "Profile", "Home"]:
        tab = wait.until(EC.element_to_be_clickable((AppiumBy.ACCESSIBILITY_ID, label)))
        tab.click()
    assert android_driver.find_element(AppiumBy.ID, "com.example.tourcompanion:id/panelHome").is_displayed()


def test_app_008_open_ask_semmozhi_fab(android_driver, record_property):
    record_property("test_id", "APP-008")
    dismiss_auth_if_shown(android_driver)
    fab = WebDriverWait(android_driver, 10).until(
        EC.element_to_be_clickable((AppiumBy.ID, "com.example.tourcompanion:id/chatFab"))
    )
    fab.click()
    q_input = WebDriverWait(android_driver, 10).until(
        EC.presence_of_element_located((AppiumBy.ID, "com.example.tourcompanion:id/questionInput"))
    )
    assert q_input.is_displayed()


def test_app_144_empty_query_button_disabled(android_driver, record_property):
    record_property("test_id", "APP-144")
    dismiss_auth_if_shown(android_driver)
    WebDriverWait(android_driver, 10).until(
        EC.element_to_be_clickable((AppiumBy.ID, "com.example.tourcompanion:id/chatFab"))
    ).click()
    send_btn = WebDriverWait(android_driver, 10).until(
        EC.presence_of_element_located((AppiumBy.ID, "com.example.tourcompanion:id/askSemmozhiButton"))
    )
    assert not send_btn.is_enabled()


def test_app_143_ask_semmozhi_text_query(android_driver, record_property):
    record_property("test_id", "APP-143")
    dismiss_auth_if_shown(android_driver)
    wait = WebDriverWait(android_driver, 10)
    wait.until(EC.element_to_be_clickable((AppiumBy.ID, "com.example.tourcompanion:id/chatFab"))).click()
    q_input = wait.until(EC.presence_of_element_located((AppiumBy.ID, "com.example.tourcompanion:id/questionInput")))
    q_input.send_keys("Emergency helpline in India")
    wait.until(EC.element_to_be_clickable((AppiumBy.ID, "com.example.tourcompanion:id/askSemmozhiButton"))).click()
    reply = wait.until(
        EC.presence_of_element_located((AppiumBy.ANDROID_UIAUTOMATOR, 'new UiSelector().textContains("112")'))
    )
    assert reply.is_displayed()


def test_app_009_open_emergency_banner(android_driver, record_property):
    record_property("test_id", "APP-009")
    dismiss_auth_if_shown(android_driver)
    WebDriverWait(android_driver, 10).until(
        EC.element_to_be_clickable((AppiumBy.ID, "com.example.tourcompanion:id/emergencyButton"))
    ).click()
    title = WebDriverWait(android_driver, 10).until(
        EC.presence_of_element_located((AppiumBy.ANDROID_UIAUTOMATOR, 'new UiSelector().textContains("112")'))
    )
    assert title.is_displayed()
