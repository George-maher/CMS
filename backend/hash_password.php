<?php

// Generate a bcrypt hash for 'password123'
$hash = password_hash('password123', PASSWORD_BCRYPT);
echo 'Hash: '.$hash."\n";
