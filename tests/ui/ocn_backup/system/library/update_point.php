<?php
namespace OcnBackup;

final class UpdatePoint {
	public function __construct(private object $db, private string $revision, array $context) {
		if ($context['prefix'] !== DB_PREFIX || $context['core'] !== VERSION) throw new \RuntimeException('context');
	}

	public function prepare(): array {
		if ($this->db->fail === 'prepare') throw new \RuntimeException('internal detail');
		if ($this->db->fail === 'revision') $this->db->report['files'][] = 'new-file.php';
		return ['id' => str_repeat('a', 32), 'revision' => $this->revision, 'contract' => 1, 'verified' => true];
	}

	public function check(array $receipt): array {
		if ($this->db->fail === 'check') throw new \RuntimeException('internal detail');
		if ($this->db->fail === 'unverified') $receipt['verified'] = false;
		if ($this->db->fail === 'contract') $receipt['contract'] = 2;
		return $receipt;
	}
}
