<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per message of the service mailbox that the poller has looked at. The unique
        // Message-ID is what makes a poll that overlaps the previous one harmless: the messages are
        // never marked as read (the app has Mail.Read only), so this table is the only memory.
        // It never holds a message body, only what is needed to diagnose why a mail was ignored.
        Schema::create('inbound_messages', function (Blueprint $table) {
            $table->id();
            // The normalized key (see InboundMessage::normalizeMessageId): printable ASCII or a SHA-256. On MySQL and
            // MariaDB it is compared byte for byte, not with the case, accent and ignorable-character rules of the
            // default collation; 500 characters x 4 bytes stays far below the 3072-byte index limit.
            $id = $table->string('internet_message_id', 500);
            if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $id->collation('utf8mb4_bin');
            }
            $id->unique();
            $table->string('graph_id', 255)->nullable();
            $table->timestamp('received_at')->index();
            $table->string('sender', 190)->nullable();               // lower-cased address
            $table->string('subject', 255)->nullable();              // sanitized, diagnostics only
            $table->string('outcome', 24);                           // commented | ignored | error
            $table->string('reason', 64)->nullable();                // machine reason code
            $table->unsignedBigInteger('comment_id')->nullable();    // informational, no foreign key
            $table->timestamps();

            $table->index(['outcome', 'received_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbound_messages');
    }
};
