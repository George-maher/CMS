<?php

$h = password_hash('secretpassword', PASSWORD_BCRYPT);
echo 'Hash: '.$h."\n";
