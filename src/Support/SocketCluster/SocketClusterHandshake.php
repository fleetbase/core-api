<?php

namespace Fleetbase\Support\SocketCluster;

/**
 * Class SocketClusterHandshake.
 *
 * Represents a handshake message to be sent to a SocketCluster server.
 */
class SocketClusterHandshake extends SocketClusterMessage
{
    /**
     * Create a new SocketCluster Handshake Message instance.
     *
     * @param int $cid the socketcluster cid to use
     */
    public function __construct(int $cid)
    {
        parent::__construct('#handshake', [], $cid);
    }
}
