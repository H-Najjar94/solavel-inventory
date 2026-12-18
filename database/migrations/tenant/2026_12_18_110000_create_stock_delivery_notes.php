<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** SolaInv-owned delivery note (organizations without SolaCount). Additive, re-runnable, no money columns. The stock_ prefix matters: SolaCount keeps its own delivery_notes table in the same tenant database. */
return new class extends Migration {
    public function up(): void
    {
        $schema = Schema::connection($this->getConnection() ?: 'tenant');
        if ($schema->hasTable('stock_delivery_notes')) {
            return;
        }
        $schema->create('stock_delivery_notes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('organization_id')->index();
            $t->uuid('uuid');
            $t->string('owning_app', 16)->default('solainv');
            $t->string('number', 64);
            $t->unsignedBigInteger('shipment_id')->index();
            // Set only while the note is active (= shipment_id); cleared on cancel so the shipment can get a new note.
            $t->unsignedBigInteger('live_key')->nullable();
            $t->unsignedBigInteger('replaced_by_id')->nullable();
            $t->date('note_date');
            $t->string('status', 16)->default('issued'); // issued | cancelled
            $t->json('content'); // frozen at issue; never any price or cost
            $t->unsignedBigInteger('issued_by')->nullable();
            $t->timestamp('issued_at')->nullable();
            $t->string('receiver_name', 160)->nullable();
            $t->string('receiver_mobile', 40)->nullable();
            $t->date('received_at')->nullable();
            $t->text('exceptions')->nullable();
            $t->string('cancel_reason', 500)->nullable();
            $t->unsignedBigInteger('cancelled_by')->nullable();
            $t->timestamp('cancelled_at')->nullable();
            $t->timestamps();
            // One ACTIVE document per shipment (live_key), one number per organization: the backstops under the row lock.
            $t->unique(['organization_id', 'live_key'], 'stock_delivery_notes_org_live_uniq');
            $t->unique(['organization_id', 'number'], 'stock_delivery_notes_org_number_uniq');
            $t->unique(['organization_id', 'uuid'], 'stock_delivery_notes_org_uuid_uniq');
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection() ?: 'tenant')->dropIfExists('stock_delivery_notes');
    }
};
