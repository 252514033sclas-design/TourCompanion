import os
import json
import pathlib
import requests
import pytest
from selenium import webdriver
from selenium.webdriver.chrome.options import Options
from selenium.webdriver.common.by import By
from selenium.webdriver.support.ui import WebDriverWait
from selenium.webdriver.support import expected_conditions as EC

WEB_URL = os.environ.get("SEMMOZHI_WEB_URL", "http://127.0.0.1:4173")
API_URL = os.environ.get("SEMMOZHI_API_URL", "http://127.0.0.1:8080/api")
SCREENSHOT_DIR = pathlib.Path("ci-tests/reports/selenium/screenshots")
SCREENSHOT_DIR.mkdir(parents=True, exist_ok=True)


@pytest.fixture
def driver(request):
    opts = Options()
    opts.add_argument("--headless=new")
    opts.add_argument("--no-sandbox")
    opts.add_argument("--disable-dev-shm-usage")
    opts.add_argument("--window-size=1280,800")
    drv = webdriver.Chrome(options=opts)
    drv.implicitly_wait(4)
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


def login_via_ui(drv, email="ci.tester@semmozhi.test", password="password"):
    drv.get(f"{WEB_URL}/#/login")
    wait = WebDriverWait(drv, 10)
    email_el = wait.until(EC.presence_of_element_located((By.CSS_SELECTOR, "input[type='email']")))
    pass_el = drv.find_element(By.CSS_SELECTOR, "input[type='password']")
    email_el.clear()
    email_el.send_keys(email)
    pass_el.clear()
    pass_el.send_keys(password)
    drv.find_element(By.CSS_SELECTOR, "button[type='submit']").click()
    wait.until(lambda d: "#/login" not in d.current_url)


def test_sel_001_valid_login(driver, record_property):
    record_property("test_id", "SEL-001")
    login_via_ui(driver)
    assert "#/login" not in driver.current_url


def test_sel_002_invalid_password(driver, record_property):
    record_property("test_id", "SEL-002")
    driver.get(f"{WEB_URL}/#/login")
    wait = WebDriverWait(driver, 10)
    wait.until(EC.presence_of_element_located((By.CSS_SELECTOR, "input[type='email']"))).send_keys("ci.tester@semmozhi.test")
    driver.find_element(By.CSS_SELECTOR, "input[type='password']").send_keys("WrongPass999")
    driver.find_element(By.CSS_SELECTOR, "button[type='submit']").click()
    wait.until(lambda d: "#/login" in d.current_url)
    assert "#/login" in driver.current_url


def test_sel_004_empty_login_fields(driver, record_property):
    record_property("test_id", "SEL-004")
    driver.get(f"{WEB_URL}/#/login")
    WebDriverWait(driver, 10).until(EC.element_to_be_clickable((By.CSS_SELECTOR, "button[type='submit']"))).click()
    assert "#/login" in driver.current_url


def test_sel_009_session_persists_on_reload(driver, record_property):
    record_property("test_id", "SEL-009")
    login_via_ui(driver)
    driver.get(f"{WEB_URL}/#/explore")
    driver.refresh()
    WebDriverWait(driver, 10).until(lambda d: "Explore" in d.find_element(By.TAG_NAME, "body").text)
    assert "#/login" not in driver.current_url


def test_sel_015_profile_page_renders(driver, record_property):
    record_property("test_id", "SEL-015")
    login_via_ui(driver)
    driver.get(f"{WEB_URL}/#/profile")
    body = WebDriverWait(driver, 10).until(lambda d: d.find_element(By.TAG_NAME, "body").text)
    assert "CI Test Traveller" in body or "ci.tester@semmozhi.test" in body


def test_sel_016_settings_language_persists(driver, record_property):
    record_property("test_id", "SEL-016")
    login_via_ui(driver)
    driver.get(f"{WEB_URL}/#/settings")
    wait = WebDriverWait(driver, 10)
    ta_btn = wait.until(EC.element_to_be_clickable((By.XPATH, "//button[contains(., 'Tamil')]")))
    ta_btn.click()
    driver.refresh()
    saved = driver.execute_script("return localStorage.getItem('tc_language');")
    assert saved == "ta"


def test_sel_033_explore_marina_beach(driver, record_property):
    record_property("test_id", "SEL-033")
    login_via_ui(driver)
    driver.get(f"{WEB_URL}/#/explore")
    wait = WebDriverWait(driver, 10)
    search_box = wait.until(EC.presence_of_element_located((By.CSS_SELECTOR, "input[placeholder*='Search']")))
    search_box.send_keys("Marina Beach")
    wait.until(lambda d: "Marina Beach" in d.find_element(By.TAG_NAME, "body").text)
    assert "Marina Beach" in driver.find_element(By.TAG_NAME, "body").text


def test_sel_117_category_filter_beach(driver, record_property):
    record_property("test_id", "SEL-117")
    login_via_ui(driver)
    driver.get(f"{WEB_URL}/#/explore")
    wait = WebDriverWait(driver, 10)
    select_el = wait.until(EC.presence_of_element_located((By.TAG_NAME, "select")))
    for opt in select_el.find_elements(By.TAG_NAME, "option"):
        if opt.text.strip() == "Beach":
            opt.click()
            break
    wait.until(lambda d: "Marina Beach" in d.find_element(By.TAG_NAME, "body").text)
    assert "Marina Beach" in driver.find_element(By.TAG_NAME, "body").text


def test_sel_125_travel_tips_page(driver, record_property):
    record_property("test_id", "SEL-125")
    login_via_ui(driver)
    driver.get(f"{WEB_URL}/#/tips")
    wait = WebDriverWait(driver, 10)
    wait.until(lambda d: "Water" in d.find_element(By.TAG_NAME, "body").text or "Travel Tips" in d.find_element(By.TAG_NAME, "body").text)
    assert "Travel Tips" in driver.find_element(By.TAG_NAME, "body").text


def test_sel_137_useful_phrases_page(driver, record_property):
    record_property("test_id", "SEL-137")
    login_via_ui(driver)
    driver.get(f"{WEB_URL}/#/phrases")
    wait = WebDriverWait(driver, 10)
    wait.until(lambda d: "Vanakkam" in d.find_element(By.TAG_NAME, "body").text or "Phrases" in d.find_element(By.TAG_NAME, "body").text)
    assert "Phrases" in driver.find_element(By.TAG_NAME, "body").text


def test_sel_243_layover_itinerary_query_api(record_property):
    record_property("test_id", "SEL-243")
    r = requests.post(
        f"{API_URL}/query.php",
        json={"question": "I have 9 hours to board the flight in chennai I am in MGR central what are the place I can visite"},
        timeout=10,
    )
    assert r.status_code == 200
    data = r.json()
    assert data.get("intent") == "TRANSIT_ITINERARY"
    assert "Ripon Building" in data.get("answer", "")


def test_sel_244_followup_transport_query_api(record_property):
    record_property("test_id", "SEL-244")
    r = requests.post(
        f"{API_URL}/query.php",
        json={
            "question": "What are the transport I should use for mentioned places",
            "conversation_history": [
                {"role": "user", "content": "9 hours from MGR central"},
                {"role": "assistant", "content": "1. Ripon Building 2. Victoria Public Hall"},
            ],
        },
        timeout=10,
    )
    assert r.status_code == 200
    data = r.json()
    assert data.get("intent") == "FOLLOWUP_TRANSPORT"
    assert "Ripon Building" in data.get("answer", "")


def test_sel_261_health_endpoint_ok(record_property):
    record_property("test_id", "SEL-261")
    r = requests.get(f"{API_URL}/health.php", timeout=5)
    assert r.status_code == 200
    assert r.json().get("status") == "ok"


def test_sel_266_destinations_endpoint_ok(record_property):
    record_property("test_id", "SEL-266")
    r = requests.get(f"{API_URL}/destinations.php?city=Chennai", timeout=5)
    assert r.status_code == 200
    data = r.json()
    assert data.get("count", 0) >= 10
