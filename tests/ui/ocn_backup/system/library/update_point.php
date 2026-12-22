<?php
namespace OcnBackup;

final class UpdatePoint {
	public function __construct(private object $db, private string $revision, array $context) {
		if ($context['prefix'] !== DB_PREFIX || $context['core'] !== VERSION) throw new \RuntimeException('context');
	}

	public function queue(): string {
		if ($this->db->fail === 'prepare') throw new \RuntimeException('internal detail');
		return str_repeat('b', 32);
	}

	public function progress(string $ticket): array {
		if ($this->db->fail === 'revision') $this->db->report['files'][] = 'new-file.php';
		return ['state' => $this->db->fail === 'busy' ? 'running' : 'ready', 'processed' => 1, 'total' => 2, 'files' => 512];
	}

	public function consume(string $ticket): array {
		$receipt = ['id' => str_repeat('a', 32), 'revision' => $this->revision, 'contract' => 1, 'verified' => true];
		if ($this->db->fail === 'check') throw new \RuntimeException('internal detail');
		if ($this->db->fail === 'unverified') $receipt['verified'] = false;
		if ($this->db->fail === 'contract') $receipt['contract'] = 2;
		return $receipt;
	}
}
