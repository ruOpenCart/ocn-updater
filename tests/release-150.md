# OCN Updater 1.5.0

## Обновление OCN Backup 1.6.0 → 1.7.0

В центре обновлений появилась отдельная заявка для Backup. Администратор подтверждает переход, а серверный обработчик сверяет выпуск с opencart.name и GitHub, проверяет SHA-256 и устанавливает пакет. Перед завершением новый движок восстанавливает защищённую копию 1.6.0 в отдельную базу и каталог. После прерывания можно подтвердить возврат пакета и регистрации из панели.

Сначала проверьте процедуру на тестовом магазине. Остановите запись, настройте обработчик CLI и сохраните независимую копию файлов и базы. Замена файлов может уничтожить ручные правки. Возврат пакета не отменяет изменения данных магазина. Сохраните копию 1.6.0, поскольку эта версия не читает копии 1.7.0. Применяйте обновление на рабочем сайте, только если понимаете последствия.

Вы используете это ПО на свой страх и риск. Автор не несёт никакой ответственности

[Руководство](https://opencart.name/projects/ocn/updater#backup-170) · [Настройка обработчика](https://github.com/ruOpenCart/ocn-updater/blob/v1.5.0/tests/backup-install.md#panel)

## Updating OCN Backup from 1.6.0 to 1.7.0

Approve a separate Backup update in Update Center. A CLI worker checks the release against opencart.name and GitHub, verifies the ZIP digest and installs the package. Before completing the update, the new engine restores a protected 1.6.0 backup to a separate database and directory. If interrupted, you can approve recovery of the package and its registration in the admin panel.

Test the procedure on a staging store first. Stop writes, configure the CLI worker and keep an independent backup of the files and database. Replacing files can erase local edits. Package recovery does not undo store data changes. Keep the original backup because 1.6.0 cannot read backups created by 1.7.0. Proceed on a live store only if you understand the consequences.

You use this software at your own risk. The author accepts no liability whatsoever.

[Guide in Russian](https://opencart.name/projects/ocn/updater#backup-170) · [Source](https://github.com/ruOpenCart/ocn-updater)
