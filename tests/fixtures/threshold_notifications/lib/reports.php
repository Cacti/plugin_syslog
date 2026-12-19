<?php
// Cacti reports are stubbed by the isolated unit bootstrap.

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}
