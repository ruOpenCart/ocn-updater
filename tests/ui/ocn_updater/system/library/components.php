<?php
namespace OcnUpdater;

// Test double. Calls are logged in memory and never reach the network or a real database.
class Components {
	public function assertRemovable(bool $hold = false): void {
		if ($this->fixture->fail === 'guard') throw new \RuntimeException('conflict');
	}
	public function __construct(private object $fixture, bool $ru) {
		$this->fixture->componentRu = $ru;
	}

	public function install(): void {
		$this->fixture->componentCalls = [];
		$this->fixture->items = [];
		foreach (['ocn_slider', 'ocn_wall', 're', 'ocn_updater', 'ocn_backup'] as $code) {
			$this->fixture->items[$code] = [
				'code' => $code, 'name' => '<slider>', 'current' => '1.0.0', 'latest' => '1.0.1',
				'url' => $code === 'ocn_wall' ? 'https://example.invalid/file' : 'https://github.com/ruOpenCart/ocn-slider/releases/tag/v1.0.1',
				'state' => 'available', 'checked' => '2026-01-01 12:30', 'backup' => '', 'previous' => '',
				'revision' => 'initial', 'can_preview' => true, 'can_update' => false, 'can_restore' => false, 'migration' => []
			];
		}
	}

	public function listing(): array {
		if ($this->fixture->fail === 'listing') {
			throw new \RuntimeException('internal detail');
		}
		return array_values($this->fixture->items);
	}

	public function refresh(string $code = ''): void {
		$this->fixture->componentCalls[] = ['refresh', $code];
	}

	public function preview(string $code, string $revision): void {
		$this->fixture->componentCalls[] = ['preview', $code, $revision];
		$this->fixture->items[$code] = array_replace($this->fixture->items[$code], [
			'revision' => 'first', 'can_preview' => false, 'can_update' => true, 'migration' => ['<plan>']
		]);
	}

	public function update(string $code, string $revision): void {
		if ($this->fixture->fail !== '') {
			throw new \RuntimeException($this->fixture->fail);
		}

		$this->fixture->componentCalls[] = ['update', $code, $revision];
		$this->fixture->items[$code] = array_replace($this->fixture->items[$code], [
			'state' => 'current', 'revision' => 'second', 'can_update' => false, 'can_restore' => true,
			'backup' => '2026-01-01 13:00', 'previous' => '1.0.0', 'current' => '1.0.1'
		]);
	}

	public function restore(string $code, string $revision): void {
		$this->fixture->componentCalls[] = ['restore', $code, $revision];
	}
}
