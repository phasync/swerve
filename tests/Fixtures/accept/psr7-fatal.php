<?php
// Fatal when declared (not an exception): a static method may not replace an instance method (#119)
class Psr7FatalBase { public function html() {} }
class Psr7Fatal extends Psr7FatalBase { private static function html() {} }
