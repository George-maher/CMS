<?php

$h = password_hash('password123', PASSWORD_BCRYPT);
echo 'Hash: '.$h."\n";
echo 'Length: '.strlen($h)."\n";
