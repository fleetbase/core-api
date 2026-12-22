<?php

namespace Fleetbase\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Http\Resources\ChatAttachment as ChatAttachmentResource;
use Fleetbase\Http\Resources\ChatLog as ChatLogResource;
use Fleetbase\Http\Resources\ChatMessage as ChatMessageResource;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasMetaAttributes;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Fleetbase\Traits\Searchable;
use Fleetbase\Traits\SendsWebhooks;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Spatie\Sluggable\HasSlug;
use Spatie\Sluggable\SlugOptions;

class ChatChannel extends Model
{
    use HasUuid;
    use HasPublicId;
    use HasApiModelBehavior;
    use HasSlug;
    use HasMetaAttributes;
    use Searchable;
    use SendsWebhooks;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'chat_channels';

    /**
     * The type of public Id to generate.
     *
     * @var string
     */
    protected $publicIdType = 'chat';

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'company_uuid',
        'created_by_uuid',
        'name',
        'slug',
        'meta',
    ];

    /**
     * These attributes that can be queried.
     *
     * @var array
     */
    protected $searchableColumns = ['name'];

    /**
     * Dynamic attributes that are appended to object.
     *
     * @var array
     */
    protected $appends = ['title', 'last_message'];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'meta'          => Json::class,
    ];

    /**
     * How many feed entries the public list call embeds in each channel. A list of fifty
     * channels used to carry every message ever sent in all of them.
     */
    public const LIST_FEED_LIMIT = 30;

    /**
     * The most feed entries one request may ask for.
     */
    public const MAX_FEED_LIMIT = 100;

    /**
     * The window `resource_feed` is cut to, set with `limitFeed()`. Null means the whole feed.
     */
    protected ?int $feedLimit = null;

    /**
     * Only entries older than this are in the feed. Null means up to now.
     */
    protected ?Carbon $feedBefore = null;

    /**
     * Whether the last feed built left older entries out.
     */
    protected bool $feedTruncated = false;

    /**
     * The feed's records when `preloadForResponse()` has already read them.
     *
     * @var array<string, Collection>|null
     */
    protected ?array $preloadedFeed = null;

    /**
     * Unread messages by user uuid, when `preloadForResponse()` has already counted them.
     *
     * @var array<string, int>
     */
    protected array $preloadedUnreadCounts = [];

    /**
     * @var SlugOptions
     */
    public function getSlugOptions(): SlugOptions
    {
        return SlugOptions::create()
            ->generateSlugsFrom('name')
            ->saveSlugsTo('slug')
            ->doNotGenerateSlugsOnUpdate();
    }

    /** on boot make creator a participant */
    public static function boot()
    {
        parent::boot();
        static::created(function ($model) {
            ChatParticipant::create([
                'company_uuid'      => $model->company_uuid,
                'user_uuid'         => $model->created_by_uuid,
                'chat_channel_uuid' => $model->uuid,
            ]);
        });
    }

    /**
     * @return BelongsTo
     */
    public function company()
    {
        return $this->belongsTo(Company::class, 'company_uuid', 'uuid');
    }

    public function createdBy(): BelongsTo|Builder
    {
        return $this->belongsTo(User::class, 'created_by_uuid', 'uuid')->withTrashed();
    }

    public function lastMessage(): HasOne|Builder
    {
        return $this->hasOne(ChatMessage::class, 'chat_channel_uuid', 'uuid')->latest();
    }

    public function participants(): HasMany|Builder
    {
        return $this->hasMany(ChatParticipant::class, 'chat_channel_uuid', 'uuid')->whereHas('user');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(ChatMessage::class, 'chat_channel_uuid', 'uuid');
    }

    public function attachments(): HasMany|Builder
    {
        return $this->hasMany(ChatAttachment::class, 'chat_channel_uuid', 'uuid')->whereNull('chat_message_uuid');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(ChatLog::class, 'chat_channel_uuid', 'uuid');
    }

    /**
     * Accessor to get the 'last_message' attribute for the chat.
     *
     * This method retrieves the last message of the chat. It uses the 'lastMessage'
     * relationship, which should be defined to return the latest message in the chat.
     *
     * @return ChatMessage|null the content of the last message in the chat, or null if no messages are available
     */
    public function getLastMessageAttribute(): ?ChatMessage
    {
        if ($this->relationLoaded('lastMessage')) {
            return $this->getRelation('lastMessage');
        }

        return $this->lastMessage()->first();
    }

    /**
     * Accessor to get the 'title' attribute for the chat.
     *
     * This method returns the name of the chat if it's set. If the name is not set, it constructs
     * the title by concatenating the names of the chat's participants, up to a specified limit to avoid performance issues
     * with large numbers of participants. In cases where there are no participant names or the chat name is empty,
     * a default title ('Untitled Chat') is provided.
     *
     * @return string the title of the chat based on its name or its participants' names
     */
    public function getTitleAttribute(): string
    {
        $title = $this->name;
        if (empty($title)) {
            $participants = $this->relationLoaded('participants') ?
            $this->participants :
            $this->participants()->get();

            $participantNames = $participants->map(function ($chatParticipant) {
                return $chatParticipant->name;
            })->filter()->slice(0, 4);

            $title = $participantNames->implode(', ');

            if (empty($title)) {
                $title = 'Untitled Chat';
            }
        }

        return $title;
    }

    /**
     * Retrieves unread messages for a given user within this chat channel.
     *
     * This method finds the chat participant record based on the user's UUID and this chat channel's UUID.
     * If the participant exists, it fetches their unread messages by invoking `getUnreadMessagesForParticipant`.
     * Returns an empty collection if the participant does not exist.
     *
     * @param User $user the user for whom to retrieve unread messages
     *
     * @return Collection a collection of unread messages; may be empty
     */
    public function getUnreadMessagesForUser(User $user): Collection
    {
        $chatParticipant = ChatParticipant::where(['user_uuid' => $user->uuid, 'chat_channel_uuid' => $this->uuid])->first();
        if ($chatParticipant) {
            return $this->getUnreadMessagesForParticipant($chatParticipant);
        }

        return collect();
    }

    /**
     * Retrieves unread messages for a specific chat participant.
     *
     * This method returns messages from this chat channel that do not have a receipt recorded for the given participant,
     * effectively returning messages that the participant has not yet read.
     *
     * @param ChatParticipant $chatParticipant the chat participant whose unread messages are to be retrieved
     *
     * @return Collection a collection of unread messages; may be empty
     */
    public function getUnreadMessagesForParticipant(ChatParticipant $chatParticipant): Collection
    {
        return $this->messages()->where('sender_uuid', '!=', $chatParticipant->uuid)->whereDoesntHave('receipts', function ($query) use ($chatParticipant) {
            $query->where('participant_uuid', $chatParticipant->uuid);
        })->get();
    }

    /**
     * Retrieves the count of unread messages for a given user within this chat channel.
     *
     * This method identifies the chat participant record using the user's UUID and the chat channel's UUID.
     * It then counts the unread messages for that participant by checking messages that lack a receipt for this participant.
     * If the participant is not found in this channel, it returns a count of zero.
     *
     * @param User $user the user for whom to count unread messages
     *
     * @return int the count of unread messages
     */
    public function getUnreadMessageCountForUser(User $user): int
    {
        if (array_key_exists($user->uuid, $this->preloadedUnreadCounts)) {
            return $this->preloadedUnreadCounts[$user->uuid];
        }

        $chatParticipant = ChatParticipant::where(['user_uuid' => $user->uuid, 'chat_channel_uuid' => $this->uuid])->first();
        if ($chatParticipant) {
            return $this->messages()->where('sender_uuid', '!=', $chatParticipant->uuid)->whereDoesntHave('receipts', function ($query) use ($chatParticipant) {
                $query->where('participant_uuid', $chatParticipant->uuid);
            })->count();
        }

        return 0;
    }

    /**
     * The unread messages a user has in each of these channels, counted together.
     *
     * The same messages `getUnreadMessageCountForUser()` counts one channel at a time: not sent
     * by the user, and without a receipt of theirs. A channel they do not take part in counts 0.
     *
     * @param iterable<string> $channelUuids
     *
     * @return array<string, int> the count by channel uuid
     */
    public static function unreadCountsForUser(User $user, iterable $channelUuids): array
    {
        $counts       = collect($channelUuids)->mapWithKeys(fn ($uuid) => [$uuid => 0])->all();
        $participants = static::participantUuidsForUser($user, array_keys($counts));
        if (!$participants) {
            return $counts;
        }

        $unread = ChatMessage::query()
            ->toBase()
            ->join('chat_participants as reader', 'reader.chat_channel_uuid', '=', 'chat_messages.chat_channel_uuid')
            ->whereIn('reader.uuid', array_values($participants))
            ->whereColumn('chat_messages.sender_uuid', '!=', 'reader.uuid')
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('chat_receipts')
                    ->whereColumn('chat_receipts.chat_message_uuid', 'chat_messages.uuid')
                    ->whereColumn('chat_receipts.participant_uuid', 'reader.uuid')
                    ->whereNull('chat_receipts.deleted_at');
            })
            ->groupBy('chat_messages.chat_channel_uuid')
            ->selectRaw('chat_messages.chat_channel_uuid as channel_uuid, count(*) as unread')
            ->pluck('unread', 'channel_uuid');

        foreach ($unread as $channelUuid => $count) {
            $counts[$channelUuid] = (int) $count;
        }

        return $counts;
    }

    /**
     * Who the user is in each of these channels.
     *
     * @param array<int, string> $channelUuids
     *
     * @return array<string, string> the participant uuid by channel uuid
     */
    public static function participantUuidsForUser(User $user, array $channelUuids): array
    {
        // One participant a channel, as the count for a single channel takes.
        return ChatParticipant::query()
            ->toBase()
            ->where('user_uuid', $user->uuid)
            ->whereIn('chat_channel_uuid', $channelUuids)
            ->get(['uuid', 'chat_channel_uuid'])
            ->unique('chat_channel_uuid')
            ->pluck('uuid', 'chat_channel_uuid')
            ->all();
    }

    /**
     * Read everything the channel resource shows for these channels at once: participants, feed,
     * last message, unread count. Without it each channel, message, receipt and log reads its
     * own, so a list of thirty chats took some nine hundred queries. The response is the same.
     *
     * A channel whose feed was cut with `limitFeed()` finds its own window, and the rest is shared.
     *
     * @param iterable<ChatChannel> $channels
     * @param User|null             $reader   count what this user has not read
     */
    public static function preloadForResponse(iterable $channels, ?User $reader = null): void
    {
        $channels = (new static())->newCollection(collect($channels)->all());
        if ($channels->isEmpty()) {
            return;
        }

        $channels->load('participants');
        $whole = $channels->filter(fn (ChatChannel $channel) => $channel->feedLimit === null && $channel->feedBefore === null);
        $feeds = [];
        foreach (['messages', 'attachments', 'logs'] as $relation) {
            $feeds[$relation] = $whole->isEmpty() ? collect() : (new static())->{$relation}()->getRelated()->newQuery()
                ->setEagerLoads([])
                ->whereIn('chat_channel_uuid', $whole->pluck('uuid')->all())
                ->when($relation === 'attachments', fn ($query) => $query->whereNull('chat_message_uuid'))
                ->get()
                ->groupBy('chat_channel_uuid');
        }

        $messages    = new EloquentCollection();
        $attachments = new EloquentCollection();
        $logs        = new EloquentCollection();
        foreach ($channels as $channel) {
            $records = $channel->feedLimit === null && $channel->feedBefore === null
                ? array_map(fn ($feed) => $feed->get($channel->uuid, collect()), $feeds)
                : $channel->feedRecords(false);

            $channel->preloadedFeed = $records;
            $channel->setRelation('lastMessage', $channel->lastMessageIn($records['messages']));

            $messages    = $messages->concat($records['messages']);
            $attachments = $attachments->concat($records['attachments']);
            $logs        = $logs->concat($records['logs']);
            if ($channel->last_message && !$records['messages']->contains($channel->last_message)) {
                $messages->push($channel->last_message);
            }
        }

        $messages->load(['sender', 'attachments.file', 'receipts.participant']);
        $attachments->load('file');
        $logs->load('initiator');
        ChatLog::preloadSubjects($logs);

        // Each of these names its channel in public responses: it is the one it was read from.
        $byUuid       = $channels->keyBy('uuid')->map->withoutRelations();
        $participants = $channels->flatMap->participants->concat($messages->pluck('sender')->filter());
        $participants->concat($messages)->concat($attachments)->concat($messages->flatMap->attachments)->concat($logs)
            ->each(function ($record) use ($byUuid) {
                if ($channel = $byUuid->get($record->chat_channel_uuid)) {
                    $record->setRelation('chatChannel', $channel);
                }
            });
        foreach ($messages as $message) {
            $bare = $message->withoutRelations();
            $message->attachments->concat($message->receipts)->each(
                fn ($record) => $record->setRelation($record instanceof ChatAttachment ? 'message' : 'chatMessage', $bare)
            );
        }

        $users = $participants->concat($messages->flatMap->receipts->pluck('participant'))->pluck('user')->filter();
        (new User())->newCollection($users->all())->loadMissing('avatar');

        if ($reader) {
            $counts = static::unreadCountsForUser($reader, $channels->pluck('uuid'));
            foreach ($channels as $channel) {
                $channel->preloadedUnreadCounts[$reader->uuid] = $counts[$channel->uuid];
            }
        }
    }

    /**
     * The channel's last message, given the messages in its feed. The feed holds every entry
     * newer than its oldest, so its last message is the channel's; a feed that ends earlier, or
     * was cut before any message, does not say.
     */
    protected function lastMessageIn(Collection $messages): ?ChatMessage
    {
        if ($this->feedBefore === null && ($messages->isNotEmpty() || !$this->feedTruncated)) {
            return $messages->reduce(fn ($last, $message) => !$last || $message->created_at > $last->created_at ? $message : $last);
        }

        return $this->lastMessage()->first();
    }

    /**
     * Accessor to get the 'feed' attribute for the chat.
     *
     * This method aggregates and returns a feed of different types of chat-related
     * data, including messages, attachments, and logs, sorted in chronological order.
     * It provides a unified view of the chat channel activity.
     *
     * @return Collection the aggregated feed of chat activities
     */
    public function getFeedAttribute(): Collection
    {
        $messages = $this->messages()->get()->map(function ($message) {
            return ['type' => 'message', 'data' => $message, 'created_at' => $message->created_at];
        });

        $attachments = $this->attachments()->get()->map(function ($attachment) {
            return ['type' => 'attachment', 'data' => $attachment, 'created_at' => $attachment->created_at];
        });

        $logs = $this->logs()->get()->map(function ($log) {
            return ['type' => 'log', 'data' => $log, 'created_at' => $log->created_at];
        });

        $feed = collect([...$messages, ...$attachments, ...$logs])->sortBy('created_at')->values();

        return $feed;
    }

    /**
     * Accessor to get the 'resource_feed' attribute for the chat.
     *
     * This method aggregates messages, attachments, and logs related to the chat,
     * transforms them into their respective HTTP resources, and returns them as a unified feed.
     * Each item in the feed is an array containing the type (message, attachment, log),
     * the corresponding HTTP resource, and the creation timestamp. The feed is sorted in
     * ascending order of creation time, so the most recent activities are listed last.
     * This method is particularly useful for generating standardized API responses
     * that encapsulate the diverse activities within a chat channel.
     *
     * The whole feed unless `limitFeed()` was called first.
     *
     * @return Collection the aggregated and resource-formatted feed of chat activities
     */
    public function getResourceFeedAttribute(): Collection
    {
        $records = $this->feedRecords();

        $messages = $records['messages']->map(function ($message) {
            return ['type' => 'message', 'data' => new ChatMessageResource($message), 'created_at' => $message->created_at];
        });

        $attachments = $records['attachments']->map(function ($attachment) {
            return ['type' => 'attachment', 'data' => new ChatAttachmentResource($attachment), 'created_at' => $attachment->created_at];
        });

        $logs = $records['logs']->map(function ($log) {
            return ['type' => 'log', 'data' => new ChatLogResource($log), 'created_at' => $log->created_at];
        });

        $feed = collect([...$messages, ...$attachments, ...$logs])->sortBy('created_at')->values();

        return $feed;
    }

    /**
     * Cut `resource_feed` to the most recent `$limit` entries, optionally only those older than
     * `$before`. Passing neither puts the whole feed back.
     */
    public function limitFeed(?int $limit, ?Carbon $before = null): static
    {
        $this->feedLimit  = $limit === null ? null : max(1, min($limit, self::MAX_FEED_LIMIT));
        $this->feedBefore = $before;
        // What was read for the window before this one.
        $this->preloadedFeed = null;

        return $this;
    }

    /**
     * Whether the feed last built by `resource_feed` left older entries out, so a client
     * knows there is more to ask for.
     */
    public function feedWasTruncated(): bool
    {
        return $this->feedTruncated;
    }

    /**
     * The messages, attachments and logs that make up the feed, inside the window set by
     * `limitFeed()`.
     *
     * A cut never lands inside a second: timestamps are whole seconds, so entries written in
     * the same second as the oldest one kept are kept too (a page can run a little over the
     * limit). That is what lets a client ask for "older than the oldest entry I have" without
     * losing the ones that shared its timestamp.
     *
     * @param bool $withRelations false leaves the records' own relations to be loaded later
     *
     * @return array<string, Collection>
     */
    protected function feedRecords(bool $withRelations = true): array
    {
        if ($this->preloadedFeed !== null) {
            return $this->preloadedFeed;
        }

        $relations           = ['messages', 'attachments', 'logs'];
        $before              = $this->feedBefore;
        $this->feedTruncated = false;

        $window = function (string $relation) use ($before) {
            $query = $this->{$relation}();

            return $before ? $query->where('created_at', '<', $before) : $query;
        };

        $since = null;
        if ($this->feedLimit !== null) {
            // Read only the timestamps first, so the cut is found without loading messages
            // that will not be sent.
            $timestamps = collect();
            foreach ($relations as $relation) {
                $timestamps = $timestamps->concat($window($relation)->latest()->limit($this->feedLimit + 1)->pluck('created_at'));
            }

            if ($timestamps->count() > $this->feedLimit) {
                $this->feedTruncated = true;
                $since               = $timestamps->sortDesc()->values()->get($this->feedLimit - 1);
            }
        }

        $records = [];
        foreach ($relations as $relation) {
            $query              = $withRelations ? $window($relation) : $window($relation)->setEagerLoads([]);
            $records[$relation] = ($since ? $query->where('created_at', '>=', $since) : $query)->get();
        }

        return $records;
    }
}
