<?php

	// Run weekly from cron: php update-irs-index.php
	if (PHP_SAPI !== 'cli') {
		http_response_code(403);
		exit;
	}

	require(__DIR__ . '/ProPublica.php');

	try {
		$foo = new ProPublica();

		foreach ($foo->updateIrsIndex() as $year => $count) {
			echo "$year: $count filings\n";
		}
	} catch (Exception $e) {
		fwrite(STDERR, $e->getMessage() . "\n");
		exit(1);
	}

?>
