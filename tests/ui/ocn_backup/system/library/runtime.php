<?php
namespace OcnBackup;

final class Runtime {
	public static function open(): object {
		return $GLOBALS['db'];
	}
}
