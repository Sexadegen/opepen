<?php
// OpenSea API key for listings.php and sales.php.
// Set OPENSEA_API_KEY in the server environment, or paste a key between the quotes.
// Leave this empty when no key is available. Do not commit a real key.
$env = getenv('OPENSEA_API_KEY');
if (is_string($env) && $env !== '') return $env;
return 'd8582098ae8443b68d190d44cd264bb1';
