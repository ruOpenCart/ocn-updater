<?php
namespace OcnUpdater;

// Fake offline service for the controller test only. No shop files, database or network.
class Updater {
	public function __construct(private object $fixture, bool $ru) {
		$this->fixture->ru = $ru;
	}

	public function inspect(): array {
		if ($this->fixture->fail === 'inspect') {
			throw new \RuntimeException('internal detail');
		}
		return $this->fixture->report;
	}

	public function install(): void {
		$this->fixture->calls[] = 'install';
	}

	public function apply(): void {
		if ($this->fixture->fail === 'apply') {
			throw new \RuntimeException('internal detail');
		}
		$this->fixture->calls[] = 'apply';
	}

	public function rollback(): void {
		$this->fixture->calls[] = 'rollback';
	}

	public function rollbackPrevious(): void {
		$this->fixture->calls[] = 'previous';
	}
}
