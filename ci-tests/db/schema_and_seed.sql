-- TourCompanion / Semmozhi CI Test Database Schema & Seed Data
-- Matches exact production PHP backend expectations (tourcompanion_test)

CREATE TABLE IF NOT EXISTS users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  email VARCHAR(190) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  language VARCHAR(10) NOT NULL DEFAULT 'en',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS destinations (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(150) NOT NULL,
  name_ta VARCHAR(150) NULL,
  name_hi VARCHAR(150) NULL,
  city VARCHAR(80) NOT NULL DEFAULT 'Chennai',
  district VARCHAR(80) NOT NULL DEFAULT 'Chennai',
  area VARCHAR(100) NULL,
  category VARCHAR(80) NOT NULL,
  search_tags TEXT NULL,
  overview TEXT NULL,
  timings VARCHAR(255) NULL,
  entry_fee VARCHAR(255) NULL,
  best_time_to_visit VARCHAR(255) NULL,
  visit_duration_min SMALLINT UNSIGNED NULL,
  how_to_reach TEXT NULL,
  nearest_metro VARCHAR(120) NULL,
  nearest_bus_stop VARCHAR(120) NULL,
  things_to_do TEXT NULL,
  safety_tips TEXT NULL,
  nearby_attractions TEXT NULL,
  source_url VARCHAR(500) NULL,
  verified_on DATE NULL,
  latitude DECIMAL(10,7) NULL,
  longitude DECIMAL(10,7) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS destination_aliases (
  id INT AUTO_INCREMENT PRIMARY KEY,
  destination_id INT NOT NULL,
  alias VARCHAR(150) NOT NULL,
  language VARCHAR(10) NOT NULL DEFAULT 'en',
  FOREIGN KEY (destination_id) REFERENCES destinations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS travel_tips (
  id INT AUTO_INCREMENT PRIMARY KEY,
  topic VARCHAR(120) NOT NULL,
  keywords TEXT NULL,
  answer TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS useful_phrases (
  id INT AUTO_INCREMENT PRIMARY KEY,
  language VARCHAR(20) NOT NULL,
  category VARCHAR(80) NOT NULL,
  phrase VARCHAR(255) NOT NULL,
  meaning VARCHAR(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS safety_checkins (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  status VARCHAR(30) NOT NULL DEFAULT 'safe',
  note VARCHAR(255) NULL,
  latitude DECIMAL(10,7) NULL,
  longitude DECIMAL(10,7) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  checked_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS query_logs (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NULL,
  question TEXT NOT NULL,
  answer TEXT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS transport_agencies (
  agency_id VARCHAR(30) NOT NULL,
  agency_name VARCHAR(150) NOT NULL,
  agency_url VARCHAR(255) DEFAULT NULL,
  agency_timezone VARCHAR(50) DEFAULT 'Asia/Kolkata',
  agency_phone VARCHAR(50) DEFAULT NULL,
  agency_lang VARCHAR(10) DEFAULT NULL,
  agency_fare_url VARCHAR(255) DEFAULT NULL,
  agency_email VARCHAR(100) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (agency_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS transport_stops (
  stop_id VARCHAR(50) NOT NULL,
  stop_name VARCHAR(200) NOT NULL,
  stop_lat DECIMAL(10,7) NOT NULL,
  stop_lon DECIMAL(10,7) NOT NULL,
  stop_desc VARCHAR(255) DEFAULT NULL,
  zone_id VARCHAR(50) DEFAULT NULL,
  location_type INT NOT NULL DEFAULT 0,
  parent_station VARCHAR(50) DEFAULT NULL,
  platform_code VARCHAR(20) DEFAULT NULL,
  stop_code VARCHAR(20) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (stop_id),
  KEY idx_stops_lat_lon (stop_lat, stop_lon),
  KEY idx_stops_name (stop_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS transport_stop_aliases (
  id INT AUTO_INCREMENT PRIMARY KEY,
  stop_id VARCHAR(50) NOT NULL,
  alias VARCHAR(150) NOT NULL,
  FOREIGN KEY (stop_id) REFERENCES transport_stops(stop_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS transport_routes (
  route_id VARCHAR(50) NOT NULL,
  agency_id VARCHAR(30) DEFAULT NULL,
  route_short_name VARCHAR(50) NOT NULL,
  route_long_name VARCHAR(255) NOT NULL,
  route_type INT NOT NULL,
  route_desc VARCHAR(100) DEFAULT NULL,
  route_color VARCHAR(10) DEFAULT NULL,
  route_text_color VARCHAR(10) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (route_id),
  KEY idx_routes_agency (agency_id),
  KEY idx_routes_short_name (route_short_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS transport_route_stops (
  id INT AUTO_INCREMENT PRIMARY KEY,
  route_id VARCHAR(50) NOT NULL,
  stop_id VARCHAR(50) NOT NULL,
  stop_sequence INT NOT NULL,
  FOREIGN KEY (route_id) REFERENCES transport_routes(route_id) ON DELETE CASCADE,
  FOREIGN KEY (stop_id) REFERENCES transport_stops(stop_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS transport_transfers (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  from_stop_id VARCHAR(50) NOT NULL,
  to_stop_id VARCHAR(50) NOT NULL,
  from_route_id VARCHAR(50) DEFAULT NULL,
  to_route_id VARCHAR(50) DEFAULT NULL,
  transfer_type INT NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed CI test user (password: password)
INSERT INTO users (id, name, email, password_hash, language) VALUES
(1, 'CI Test Traveller', 'ci.tester@semmozhi.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'en'),
(2, 'CI Test Traveller 2', 'user2@example.com', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'en');

-- Seed verified Chennai destinations
INSERT INTO destinations (id, name, city, area, category, search_tags, overview, timings, entry_fee, best_time_to_visit, how_to_reach, nearest_metro, nearest_bus_stop, things_to_do, safety_tips, nearby_attractions, latitude, longitude, is_active) VALUES
(1, 'Marina Beach', 'Chennai', 'Triplicane', 'Beach', 'marina,beach,lighthouse,sea', 'Iconic urban beach along the Bay of Bengal.', 'Open 24 hours', 'Free', 'Early morning or evening', 'MTC Bus 27D or MRTS to Chepauk / Light House', 'Government Estate', 'Marina Beach', 'Evening walk, Marina Lighthouse', 'Avoid swimming in strong currents', 'Anna Memorial, Vivekananda House', 13.0500000, 80.2824000, 1),
(2, 'Kapaleeshwarar Temple', 'Chennai', 'Mylapore', 'Religious Heritage', 'kapali,temple,mylapore,shiva', 'Historic Dravidian-style temple in Mylapore.', '5:30 AM - 12:00 PM, 4:00 PM - 9:00 PM', 'Free', 'Morning or evening aarti', 'MRTS to Thirumayilai or MTC Bus 21L', 'Thirumayilai MRTS', 'Mylapore Tank', 'Explore temple tank and gopuram', 'Dress modestly and remove footwear', 'Santhome Basilica, Mylapore Tank', 13.0338000, 80.2698000, 1),
(3, 'Fort St. George', 'Chennai', 'George Town', 'Heritage', 'fort,museum,british,george town', 'Historic 1644 fortress housing the Fort Museum.', '9:00 AM - 5:00 PM (Closed Friday)', 'INR 15 (Indian), INR 200 (Foreign)', 'Morning', 'CMRL Blue Line to High Court or Suburban Rail to Beach', 'High Court Metro', 'Secretariat', 'Visit Fort Museum and St. Marys Church', 'Carry valid photo ID', 'High Court, Ripon Building', 13.0797000, 80.2870000, 1),
(4, 'Government Museum, Egmore', 'Chennai', 'Egmore', 'Museum & Culture', 'museum,egmore,art gallery,bronze', 'Second oldest museum in India featuring Chola bronzes.', '9:30 AM - 5:00 PM (Closed Friday)', 'INR 15', '10:00 AM - 3:00 PM', 'Egmore Railway/Metro Station or MTC Bus on Pantheon Rd', 'Egmore Metro', 'Museum Egmore', 'Chola Bronze Gallery, National Art Gallery', 'Photography restricted in select galleries', 'Connemara Public Library', 13.0711000, 80.2569000, 1),
(5, 'Ripon Building', 'Chennai', 'Park Town', 'Heritage', 'ripon,central,corporation,white building', 'Neoclassical heritage headquarters near Chennai Central.', 'Exterior viewing; restricted office hours', 'Free exterior view', 'Morning or evening', 'Walk 2 mins from MGR Chennai Central', 'Puratchi Thalaivar Dr. M.G. Ramachandran Central', 'Chennai Central', 'Architectural photography', 'Stay on public pedestrian walkways', 'Victoria Public Hall', 13.0817000, 80.2716000, 1),
(6, 'Victoria Public Hall', 'Chennai', 'Park Town', 'Heritage', 'victoria hall,park town,central', 'Historic 1890 civic hall next to Ripon Building.', 'Check GCC visitor schedule; Tuesday closed', 'Adult INR 25', 'Morning', 'Walk from MGR Chennai Central', 'Central Metro', 'Chennai Central', 'Heritage tour', 'Verify current visitor hours', 'Ripon Building', 13.0819000, 80.2726000, 1),
(7, 'Connemara Public Library', 'Chennai', 'Egmore', 'Museum & Culture', 'library,connemara,egmore,books', 'Historic deposit library in Egmore museum complex.', '8:00 AM - 8:00 PM', 'Free public access', 'Afternoon', 'Egmore Metro / Pantheon Road', 'Egmore Metro', 'Museum Egmore', 'Browse heritage reading hall', 'Maintain silence inside reading rooms', 'Government Museum, Egmore', 13.0703000, 80.2569000, 1),
(8, 'Express Avenue Mall', 'Chennai', 'Royapettah', 'Shopping Mall', 'ea,express avenue,mall,shopping', 'Major shopping and dining mall in central Chennai.', '10:00 AM - 10:00 PM', 'Free entry', 'Afternoon or evening', 'CMRL Blue Line to LIC Metro Station', 'LIC Metro', 'Royapettah', 'Shopping, dining, cinema', 'Keep belongings secure in crowds', 'Spencer Plaza, Marina Beach', 13.0587000, 80.2641000, 1),
(9, 'Phoenix Marketcity', 'Chennai', 'Velachery', 'Shopping Mall', 'phoenix,velachery,mall,shopping', 'Large lifestyle shopping mall in South Chennai.', '10:00 AM - 10:00 PM', 'Free entry', 'Evening', 'MTC Bus 21G or MRTS to Velachery', 'Guindy Metro', 'Velachery Checkpost', 'Shopping, food court, events', 'Plan extra travel time in peak hours', 'Guindy National Park', 12.9916000, 80.2166000, 1),
(10, 'Guindy National Park', 'Chennai', 'Guindy', 'Eco Park', 'guindy,park,deer,nature', 'Protected urban national park inside Chennai.', '9:00 AM - 5:30 PM (Closed Tuesday)', 'INR 20', 'Morning', 'CMRL Blue Line to Guindy / Little Mount', 'Guindy Metro', 'Guindy', 'Nature walk, Children Park', 'Do not feed wild animals', 'Birla Planetarium', 13.0050000, 80.2377000, 1),
(11, 'Adyar Eco Park', 'Chennai', 'Adyar', 'Eco Park', 'tholkappia poonga,adyar,eco park,wetland', 'Restored urban wetland and coastal ecosystem park.', '9:30 AM - 4:30 PM (Prior booking)', 'INR 20', 'Morning', 'MTC Bus to Adyar / Mandaveli', 'Greenways Road MRTS', 'Adyar', 'Guided eco trail', 'Pre-book entry slot online', 'Broken Bridge', 13.0165000, 80.2667000, 1),
(12, "Elliot's Beach", 'Chennai', 'Besant Nagar', 'Beach', 'elliots,besant nagar,bessie,beach', 'Clean, relaxed neighborhood beach in Besant Nagar.', 'Open 24 hours', 'Free', 'Sunset', 'MTC Bus 29C / 5E to Besant Nagar', 'Indira Nagar MRTS', 'Besant Nagar', 'Beach walk, cafes, Karl Schmidt Memorial', 'Avoid unlit areas late at night', 'Ashtalakshmi Temple', 12.9989000, 80.2718000, 1);

INSERT INTO destination_aliases (destination_id, alias, language) VALUES
(1, 'marina', 'en'),
(2, 'kapali temple', 'en'),
(4, 'egmore museum', 'en'),
(5, 'central building', 'en'),
(8, 'ea mall', 'en'),
(9, 'phoenix mall', 'en'),
(11, 'tholkappia poonga', 'en'),
(12, 'besant nagar beach', 'en');

INSERT INTO travel_tips (topic, keywords, answer) VALUES
('Water Safety', 'water,tap water,drinking water,bottled', 'Use sealed bottled or filtered RO water when travelling in Chennai.'),
('Transport Safety', 'taxi,cab,auto,fare,meter', 'Use official or trusted transport services like CMRL Metro, MTC buses, or app-based cabs.'),
('Emergency Helpline', 'emergency,112,police,ambulance,fire', 'Dial 112 for all emergencies in India (Police, Ambulance, Fire).');

INSERT INTO useful_phrases (language, category, phrase, meaning) VALUES
('ta', 'Greetings', 'Vanakkam (வணக்கம்)', 'Hello / Welcome'),
('ta', 'Greetings', 'Nandri (நன்றி)', 'Thank you'),
('hi', 'Greetings', 'Namaste (नमस्ते)', 'Hello'),
('en', 'Transport', 'How much to Marina Beach?', 'Asking fare politely');

INSERT INTO transport_agencies (agency_id, agency_name) VALUES
('69', 'Metropolitan Transport Corporation'),
('CMRL', 'Chennai Metro Rail Limited');

INSERT INTO transport_stops (stop_id, stop_code, stop_name, stop_lat, stop_lon) VALUES
('CEN', 'CEN', 'MGR Chennai Central', 13.0827000, 80.2707000),
('EGM', 'EGM', 'Chennai Egmore', 13.0732000, 80.2609000),
('GUI', 'GUI', 'Guindy', 13.0067000, 80.2206000),
('MAA', 'MAA', 'Chennai Airport', 12.9941000, 80.1709000),
('MAR', 'MAR', 'Marina Beach', 13.0500000, 80.2824000),
('TNG', 'TNG', 'T. Nagar', 13.0418000, 80.2341000);

INSERT INTO transport_stop_aliases (stop_id, alias) VALUES
('CEN', 'Chennai Central'),
('CEN', 'MGR Central'),
('CEN', 'Central'),
('MAA', 'Airport'),
('MAA', 'Meenambakkam'),
('MAR', 'Marina');

INSERT INTO transport_routes (route_id, agency_id, route_short_name, route_long_name, route_type) VALUES
('CMRL-BLUE', 'CMRL', 'BLUE', 'CMRL Blue Line (Central - Airport)', 1),
('MTC-27D', '69', '27D', 'MTC 27D (Central - Marina Beach)', 3),
('MTC-23C', '69', '23C', 'MTC 23C (Egmore - T. Nagar)', 3),
('CMRL-YELLOW', 'CMRL', 'YELLOW', 'CMRL Yellow Line (Corridor 4)', 1);

INSERT INTO transport_route_stops (route_id, stop_id, stop_sequence) VALUES
('CMRL-BLUE', 'CEN', 1), ('CMRL-BLUE', 'GUI', 2), ('CMRL-BLUE', 'MAA', 3),
('MTC-27D', 'CEN', 1), ('MTC-27D', 'MAR', 2),
('MTC-23C', 'EGM', 1), ('MTC-23C', 'TNG', 2);
