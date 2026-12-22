<?php

namespace Fleetbase\Http\Controllers\Internal\v1;

use Fleetbase\Http\Controllers\FleetbaseController;
use Fleetbase\Http\Resources\User as UserResource;
use Fleetbase\Models\ChatChannel;
use Fleetbase\Models\ChatParticipant;
use Fleetbase\Models\User;
use Fleetbase\Support\Auth;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;

class ChatChannelController extends FleetbaseController
{
    /**
     * The resource to query.
     *
     * @var string
     */
    public $resource = 'chat_channel';

    /**
     * How many channels the unread count lists, the most recently active first.
     */
    public const UNREAD_CHANNELS_LIMIT = 50;

    /**
     * Lists the user's chat channels, everything they show read together.
     *
     * @return \Illuminate\Http\Response
     */
    public function queryRecord(Request $request)
    {
        $response = parent::queryRecord($request);
        if ($response instanceof ResourceCollection) {
            ChatChannel::preloadForResponse($response->collection->map->resource, $this->reader($request));
        } elseif ($response instanceof JsonResource) {
            ChatChannel::preloadForResponse([$response->resource], $this->reader($request));
        }

        return $response;
    }

    /**
     * Finds one chat channel, everything it shows read together.
     *
     * @param string $id
     *
     * @return \Illuminate\Http\Response
     */
    public function findRecord(Request $request, $id)
    {
        $response = parent::findRecord($request, $id);
        $resource = is_array($response) ? data_get($response, $this->resourceSingularlName) : null;
        if ($resource instanceof JsonResource) {
            ChatChannel::preloadForResponse([$resource->resource], $this->reader($request));
        }

        return $response;
    }

    /**
     * Whose unread messages the channel resource counts.
     */
    protected function reader(Request $request): ?User
    {
        return $request->hasSession() ? Auth::getUserFromSession($request) : null;
    }

    /**
     * Creates a chat channel and optional initial participants.
     *
     * @return \Fleetbase\Http\Resources\ChatChannel|\Illuminate\Http\Response
     */
    public function createRecord(Request $request)
    {
        try {
            $name         = $request->input('chatChannel.name');
            $meta         = $request->input('chatChannel.meta', []);
            $participants = $request->inputArray('chatChannel.participants');

            $chatChannel = ChatChannel::create([
                'company_uuid'    => session('company'),
                'created_by_uuid' => session('user'),
                'name'            => $name,
                'meta'            => $meta,
            ]);

            foreach ($participants as $userId) {
                $user = $this->companyUserQuery($userId)->first();

                if (!$user || $user->uuid === session('user')) {
                    continue;
                }

                ChatParticipant::firstOrCreate([
                    'company_uuid'      => session('company'),
                    'user_uuid'         => $user->uuid,
                    'chat_channel_uuid' => $chatChannel->uuid,
                ]);
            }

            $chatChannel->refresh();
            $chatChannel->load(['participants.user', 'lastMessage']);
            $this->resource::wrap($this->resourceSingularlName);

            return new $this->resource($chatChannel);
        } catch (\Exception $e) {
            return response()->error(app()->hasDebugModeEnabled() ? $e->getMessage() : 'Unable to create chat channel.');
        }
    }

    /**
     * Query users available for a new or existing chat channel.
     *
     * @return \Fleetbase\Http\Resources\UserCollection
     */
    public function getAvailableParticipants(Request $request)
    {
        $query         = $request->input('query');
        $chatChannelId = $request->input('channel');
        $chatChannel   = $chatChannelId ? $this->companyChatChannelQuery($chatChannelId)->first() : null;

        $users = User::whereHas('companyUsers', function ($query) {
            $query->where('company_uuid', session('company'));
        })
            ->where('uuid', '!=', session('user'))
            ->when($query, function ($builder) use ($query) {
                $builder->search($query);
            });

        if ($chatChannel) {
            $participantUserUuids = $chatChannel->participants()->pluck('user_uuid');
            $users->whereNotIn('uuid', $participantUserUuids);
        }

        return UserResource::collection($users->limit(25)->get());
    }

    /**
     * Retrieves the unread message count for a specific chat channel.
     *
     * This method fetches a chat channel by its UUID and calculates the unread messages
     * for the authenticated user. It returns a JSON response with the count or an error
     * message if the chat channel is not found.
     *
     * @param string  $channelId the UUID of the chat channel
     * @param Request $request   the incoming request instance, containing the user information
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getUnreadCountForChannel(string $channelId, Request $request)
    {
        $userUuid     = $request->user()?->uuid;
        $chatChannel  = ChatChannel::where('company_uuid', session('company'))
            ->where('uuid', $channelId)
            ->whereHas('participants', function ($query) use ($userUuid) {
                $query->where('user_uuid', $userUuid);
            })
            ->first();
        if (!$chatChannel) {
            return response()->json(['error' => 'Chat channel not found.'], 404);
        }

        $unreadCount = $chatChannel->getUnreadMessageCountForUser($request->user());

        return response()->json(['unreadCount' => $unreadCount]);
    }

    /**
     * Retrieves the total unread message count across all chat channels for the current user.
     *
     * This method aggregates the unread messages for all channels in which the current user is a participant.
     * It returns the total unread count as a JSON response.
     *
     * With `channels=1` the response also lists the user's channels in the current organisation,
     * by their ids and unread count only. That is all the console's chat badge needs to count and
     * to hear of new messages, without loading the conversations themselves.
     *
     * @param Request $request the incoming request instance
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getUnreadCount(Request $request)
    {
        $user         = $request->user();
        $channelsOf   = fn () => ChatChannel::whereHas('participants', function ($query) use ($user) {
            $query->where('user_uuid', $user->uuid);
        });
        $counts       = ChatChannel::unreadCountsForUser($user, $channelsOf()->pluck('uuid'));
        $response     = ['unreadCount' => array_sum($counts)];

        if ($request->boolean('channels')) {
            $channels = $channelsOf()
                ->where('company_uuid', session('company'))
                ->select(['uuid', 'public_id', 'created_at'])
                ->withMax('messages', 'created_at')
                ->get()
                ->sortByDesc(fn ($channel) => (string) ($channel->messages_max_created_at ?? $channel->created_at))
                ->take(static::UNREAD_CHANNELS_LIMIT)
                ->values();
            $participants = ChatChannel::participantUuidsForUser($user, $channels->pluck('uuid')->all());

            $response['channels'] = $channels->map(fn ($channel) => [
                'uuid'             => $channel->uuid,
                'public_id'        => $channel->public_id,
                'participant_uuid' => $participants[$channel->uuid] ?? null,
                'unread_count'     => $counts[$channel->uuid] ?? 0,
            ]);
        }

        return response()->json($response);
    }

    protected function companyUserQuery(string $id)
    {
        return User::where(function ($query) use ($id) {
            $query->where('uuid', $id)->orWhere('public_id', $id);
        })
            ->whereHas('companyUsers', function ($query) {
                $query->where('company_uuid', session('company'));
            });
    }

    protected function companyChatChannelQuery(string $id)
    {
        return ChatChannel::where('company_uuid', session('company'))
            ->where(function ($query) use ($id) {
                $query->where('uuid', $id)->orWhere('public_id', $id);
            });
    }
}
