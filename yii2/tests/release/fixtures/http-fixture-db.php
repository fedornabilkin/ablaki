<?php
require_once __DIR__ . '/database.php';
return fixtureDatabase('sqlite:' . $fixture . '/fixture.sqlite');
