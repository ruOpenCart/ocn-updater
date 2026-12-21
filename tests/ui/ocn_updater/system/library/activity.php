<?php
namespace OcnUpdater;

final class Activity {
	public function __construct(private object $db) {}
	public function install(): void {}
	public function schedule(bool $enabled): void { $this->db->scheduled = $enabled; }
	public function settings(): array { return ['enabled'=>$this->db->scheduled ?? false, 'last'=>'', 'next'=>'']; }
	public function history(bool $errors = false): array {
		return [['created'=>'2026-01-01 00:00:00','code'=>'<script>','action'=>'auto','before'=>'','after'=>'','error'=>$errors ? 'interrupted' : '']];
	}
	public function daily(): void { $this->db->daily = true; }
	public function available(): int { return $this->db->available ?? 0; }
}
