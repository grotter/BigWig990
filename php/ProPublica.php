<?php
	
	class ProPublica {
		private $_domain = 'https://projects.propublica.org';
		private $_xmlDomain = 'https://gt990datalake-rawdata.s3.amazonaws.com/EfileData/XmlFiles/';
		private $_indexUrl = 'https://990-infrastructure.gtdata.org/irs-data/efilexml?ein=';
		private $_irsIndexUrl = 'https://apps.irs.gov/pub/epostcard/990/xml/%d/index_%d.csv';

		const CACHE_SECONDS = 86400;
		const IRS_DB = __DIR__ . '/data/irs-index.sqlite';

		// GivingTuesday's index ends in November 2023, the IRS fills in from there
		const IRS_FIRST_YEAR = 2023;

		// forms with compensation data the app can read
		const FORM_TYPES = array('990', '990EZ');

		// @see https://nccs.urban.org/project/national-taxonomy-exempt-entities-ntee-codes
		const NTEE_GROUPS = array(
			'A' => 'Arts, Culture and Humanities',
			'B' => 'Education',
			'C' => 'Environment',
			'D' => 'Animal-Related',
			'E' => 'Health Care',
			'F' => 'Mental Health and Crisis Intervention',
			'G' => 'Diseases, Disorders and Medical Disciplines',
			'H' => 'Medical Research',
			'I' => 'Crime and Legal-Related',
			'J' => 'Employment',
			'K' => 'Food, Agriculture and Nutrition',
			'L' => 'Housing and Shelter',
			'M' => 'Public Safety, Disaster Preparedness and Relief',
			'N' => 'Recreation and Sports',
			'O' => 'Youth Development',
			'P' => 'Human Services',
			'Q' => 'International, Foreign Affairs and National Security',
			'R' => 'Civil Rights, Social Action and Advocacy',
			'S' => 'Community Improvement and Capacity Building',
			'T' => 'Philanthropy, Voluntarism and Grantmaking Foundations',
			'U' => 'Science and Technology',
			'V' => 'Social Science',
			'W' => 'Public and Societal Benefit',
			'X' => 'Religion-Related',
			'Y' => 'Mutual and Membership Benefit'
		);

		public function __construct () {
			//
		}

		private function _getData ($url) {
			$ch = curl_init();
			curl_setopt($ch, CURLOPT_URL, $url);
			curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
			curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
			$result = curl_exec($ch);
	
			if ($result === false) {
				trigger_error(curl_error($ch));
				curl_close($ch);
				return false;
			}
			
			$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
			curl_close($ch);

			if ($status >= 400) {
				error_log("HTTP $status from $url");
				return false;
			}

			return $result;
		}

		private function _getJson ($url) {
			$result = $this->_getData($url);
			return $result === false ? null : json_decode($result, true);
		}

		public function getSearchResults ($query) {
			return $this->_getData($this->_domain . '/nonprofits/api/v2/search.json?q=' . urlencode($query));	
		}

		public function getXMLPaths ($ein) {
			$ein = str_pad(preg_replace('/\D/', '', (string) $ein), 9, '0', STR_PAD_LEFT);

			if (strlen($ein) !== 9 || intval($ein) === 0) {
				http_response_code(400);
				return json_encode(array('error' => 'Invalid EIN'));
			}

			$cacheFile = sys_get_temp_dir() . '/bigwig990-' . $ein . '.json';

			if (is_file($cacheFile) && time() - filemtime($cacheFile) < self::CACHE_SECONDS) {
				return file_get_contents($cacheFile);
			}

			$index = $this->_getJson($this->_indexUrl . $ein);

			if (!isset($index['body']['results'])) {
				// without this we'd silently drop most years
				http_response_code(502);
				return json_encode(array('error' => 'Could not retrieve the filing index'));
			}

			$proPublica = $this->_getJson($this->_domain . '/nonprofits/api/v2/organizations/' . intval($ein) . '.json');
			$org = isset($proPublica['organization']) ? $proPublica['organization'] : array();

			$filings = $index['body']['results'];
			$latestId = isset($org['latest_object_id']) ? (string) $org['latest_object_id'] : '';
			$ids = $this->_getObjectIds($filings, $this->_getIrsFilings($ein), $latestId);

			$name = isset($org['name']) ? $org['name'] : '';
			if ($name === '' && isset($filings[0]['OrganizationName'])) $name = $filings[0]['OrganizationName'];

			$xmlPaths = array();

			foreach ($ids as $id) {
				$xmlPaths[] = '?object_id=' . $id;
			}

			$json = json_encode(array(
				'xml' => $xmlPaths,
				'header' => $name,
				'subheader' => $this->_getSubheader($ein, $org),
				'category' => $this->_getCategory($org)
			));

			// don't hold on to a response that's missing org details
			if ($org) @file_put_contents($cacheFile, $json, LOCK_EX);

			return $json;
		}

		/**
		 * Merge filings from every source into one object ID per tax period
		 */
		private function _getObjectIds ($filings, $irsFilings, $latestId) {
			$seen = array();
			$candidates = array();
			$unverified = array();

			foreach ($filings as $filing) {
				$id = (string) $filing['ObjectId'];
				$seen[$id] = true;

				if (in_array($filing['FormType'], self::FORM_TYPES)) {
					// 2022-06-30 => 202206
					$candidates[$id] = substr(str_replace('-', '', $filing['TaxPeriod']), 0, 6);
				}
			}

			foreach ($irsFilings as $filing) {
				$id = (string) $filing['object_id'];
				if (isset($seen[$id])) continue;
				$seen[$id] = true;

				if (in_array($filing['return_type'], self::FORM_TYPES)) {
					$candidates[$id] = (string) $filing['tax_period'];
					$unverified[] = $id;
				}
			}

			if ($latestId !== '' && !isset($seen[$latestId])) {
				$candidates[$latestId] = 'latest';
				$unverified[] = $latestId;
			}

			// the IRS publishes filings before they reach the data lake
			foreach ($this->_getMissingXML($unverified) as $id) {
				unset($candidates[$id]);
			}

			// amended returns share a tax period, keep the most recent
			$ids = array();

			foreach ($candidates as $id => $period) {
				if (!isset($ids[$period]) || $id > $ids[$period]) $ids[$period] = $id;
			}

			return array_values($ids);
		}

		private function _getMissingXML ($ids) {
			$missing = array();
			$handles = array();
			$multi = curl_multi_init();

			foreach ($ids as $id) {
				$ch = curl_init($this->_xmlDomain . $id . '_public.xml');
				curl_setopt($ch, CURLOPT_NOBODY, true);
				curl_setopt($ch, CURLOPT_TIMEOUT, 15);
				curl_multi_add_handle($multi, $ch);
				$handles[$id] = $ch;
			}

			do {
				$status = curl_multi_exec($multi, $running);
				if ($running) curl_multi_select($multi);
			} while ($running && $status === CURLM_OK);

			foreach ($handles as $id => $ch) {
				if (curl_getinfo($ch, CURLINFO_RESPONSE_CODE) !== 200) $missing[] = $id;
				curl_multi_remove_handle($multi, $ch);
			}

			curl_multi_close($multi);
			return $missing;
		}

		private function _getIrsFilings ($ein) {
			if (!is_file(self::IRS_DB)) return array();

			try {
				$db = new PDO('sqlite:' . self::IRS_DB);
				$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
				$query = $db->prepare('SELECT object_id, tax_period, return_type FROM filings WHERE ein = ?');
				$query->execute(array(intval($ein)));
				return $query->fetchAll(PDO::FETCH_ASSOC);
			} catch (PDOException $e) {
				error_log('IRS index: ' . $e->getMessage());
				return array();
			}
		}

		/**
		 * Rebuild the local copy of the IRS e-file indices. The current index
		 * is only replaced once every year has loaded.
		 * @see update-irs-index.php
		 */
		public function updateIrsIndex () {
			$dir = dirname(self::IRS_DB);

			if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
				throw new RuntimeException('Could not create ' . $dir);
			}

			$tmpDb = self::IRS_DB . '.' . getmypid() . '.tmp';
			$tmpCsv = $tmpDb . '.csv';
			$counts = array();

			try {
				$db = new PDO('sqlite:' . $tmpDb);
				$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
				$db->exec('PRAGMA journal_mode = OFF');
				$db->exec('PRAGMA synchronous = OFF');
				$db->exec('CREATE TABLE filings (
					ein INTEGER, object_id INTEGER, tax_period INTEGER, return_type TEXT,
					PRIMARY KEY (ein, object_id)
				) WITHOUT ROWID');

				$currentYear = intval(date('Y'));

				for ($year = self::IRS_FIRST_YEAR; $year <= $currentYear; $year++) {
					$status = $this->_download(sprintf($this->_irsIndexUrl, $year, $year), $tmpCsv);

					// the new year's file doesn't exist until its first filings post
					if ($status === 404 && $year === $currentYear) continue;
					if ($status !== 200) throw new RuntimeException("IRS index for $year returned HTTP $status");

					$counts[$year] = $this->_loadIrsCsv($db, $tmpCsv);
					if ($counts[$year] === 0) throw new RuntimeException("IRS index for $year is empty");
				}

				$db = null;

				if (!rename($tmpDb, self::IRS_DB)) {
					throw new RuntimeException('Could not replace ' . self::IRS_DB);
				}
			} finally {
				if (is_file($tmpCsv)) unlink($tmpCsv);
				if (is_file($tmpDb)) unlink($tmpDb);
			}

			return $counts;
		}

		private function _loadIrsCsv ($db, $path) {
			$file = fopen($path, 'r');
			$header = fgetcsv($file, 0, ',', '"', '');
			$columns = array_flip($header ? $header : array());

			foreach (array('EIN', 'TAX_PERIOD', 'RETURN_TYPE', 'OBJECT_ID') as $name) {
				if (!isset($columns[$name])) throw new RuntimeException("IRS index is missing column $name");
			}

			$insert = $db->prepare('INSERT OR REPLACE INTO filings (ein, object_id, tax_period, return_type) VALUES (?, ?, ?, ?)');
			$count = 0;
			$db->beginTransaction();

			while (($row = fgetcsv($file, 0, ',', '"', '')) !== false) {
				$id = isset($row[$columns['OBJECT_ID']]) ? trim($row[$columns['OBJECT_ID']]) : '';
				if (!preg_match('/^\d{18}$/', $id)) continue;

				$insert->execute(array(
					intval($row[$columns['EIN']]),
					intval($id),
					intval($row[$columns['TAX_PERIOD']]),
					$row[$columns['RETURN_TYPE']]
				));

				$count++;
			}

			$db->commit();
			fclose($file);
			return $count;
		}

		private function _download ($url, $path) {
			$file = fopen($path, 'w');
			$ch = curl_init($url);
			curl_setopt($ch, CURLOPT_FILE, $file);
			curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
			curl_setopt($ch, CURLOPT_TIMEOUT, 600);

			$ok = curl_exec($ch);
			$error = curl_error($ch);
			$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
			fclose($file);

			if (!$ok) throw new RuntimeException("Could not download $url: $error");
			return $status;
		}

		private function _getSubheader ($ein, $org) {
			$items = array('EIN: ' . substr($ein, 0, 2) . '-' . substr($ein, 2));

			if (!empty($org['city']) && !empty($org['state'])) {
				$items[] = $org['city'] . ', ' . $org['state'];
			}

			if (!empty($org['ruling_date']) && strtotime($org['ruling_date']) !== false) {
				$items[] = 'Tax-exempt since ' . date('F Y', strtotime($org['ruling_date']));
			}

			return '<ul><li>' . implode('</li><li>', array_map('htmlspecialchars', $items)) . '</li></ul>';
		}

		private function _getCategory ($org) {
			$letter = !empty($org['ntee_code']) ? strtoupper($org['ntee_code'][0]) : '';
			if (!isset(self::NTEE_GROUPS[$letter])) return '';

			return '<p>' . htmlspecialchars(self::NTEE_GROUPS[$letter]) . '</p>';
		}

		public function getXML ($path) {
			$queryString = strpos($path, '?') !== false ? substr($path, strpos($path, '?') + 1) : $path;

			parse_str($queryString, $pathParams);

			if (isset($pathParams['object_id'])) {
				$objectId = intval($pathParams['object_id']);
				return file_get_contents($this->_xmlDomain . $objectId . '_public.xml');
			}

			return false;
		}
	}

?>
