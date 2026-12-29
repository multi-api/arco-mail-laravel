<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('arco-mail.receive.connection');
    }

    public function up(): void
    {
        // Where the feed of each mailbox was last read up to.
        Schema::create('arco_mail_cursors', function (Blueprint $table) {
            $table->string('mailbox_id')->primary();
            $table->text('cursor')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        // The messages that already fired ArcoMailReceived.
        Schema::create('arco_mail_messages', function (Blueprint $table) {
            $table->id();
            $table->string('mailbox_id');
            $table->string('message_id');
            $table->timestamp('created_at')->index();
            $table->unique(['mailbox_id', 'message_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('arco_mail_messages');
        Schema::dropIfExists('arco_mail_cursors');
    }
};
