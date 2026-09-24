//go:build linux

package main

import (
	"bufio"
	"context"
	"encoding/json"
	"errors"
	"io"
	"net"
	"time"
)

const defaultHelperSocket = "/run/milepost-agent-helper/helper.sock"

type helperClient struct {
	path string
}

type helperRequest struct {
	Action         string          `json:"action"`
	Operation      string          `json:"operation,omitempty"`
	Args           json.RawMessage `json:"args,omitempty"`
	TimeoutSeconds int             `json:"timeout_seconds,omitempty"`
	UpdateKey      string          `json:"update_key,omitempty"`
}

type helperResponse struct {
	OK          bool         `json:"ok"`
	Status      string       `json:"status,omitempty"`
	ExitCode    int          `json:"exit_code,omitempty"`
	Output      string       `json:"output,omitempty"`
	UpdateState string       `json:"update_state,omitempty"`
	Features    helperStatus `json:"features,omitempty"`
}

func newHelperClient(path string) privilegedHelper { return &helperClient{path: path} }

func (c *helperClient) Status(ctx context.Context) helperStatus {
	response, err := c.call(ctx, helperRequest{Action: "status"})
	if err != nil || !response.OK {
		return helperStatus{}
	}
	response.Features.Available = true
	return response.Features
}

func (c *helperClient) ConfirmUpdate(ctx context.Context) error {
	response, err := c.call(ctx, helperRequest{Action: "confirm_update"})
	if err != nil {
		return err
	}
	if !response.OK {
		return errors.New("update acknowledgement refused")
	}
	return nil
}

func (c *helperClient) Execute(ctx context.Context, payload nativeJobPayload) operationResult {
	response, err := c.call(ctx, helperRequest{Action: "execute", Operation: payload.Operation, Args: payload.Args, TimeoutSeconds: payload.TimeoutSeconds})
	if err != nil {
		// An update request can cross the root-helper durability boundary before a
		// socket timeout or disconnect is visible here. Move it to the correlated
		// outcome query path so a transport failure can never report a terminal
		// error while the helper continues installing the accepted transaction.
		if result, ok := ambiguousUpdateResult(payload); ok {
			return result
		}
		if errors.Is(err, context.DeadlineExceeded) {
			return operationResult{Status: "error", ExitCode: 124, Output: "helper request timed out; execution outcome is uncertain and will not be repeated"}
		}
		return operationResult{Status: "error", ExitCode: 69, Output: "privileged helper is unavailable"}
	}
	if !response.OK && response.Status == "" {
		return operationResult{Status: "error", ExitCode: 77, Output: response.Output}
	}
	if response.Status == "pending" && payload.Operation == "agent_update" && response.UpdateState == "pending" {
		return operationResult{Pending: true, UpdateKey: payload.UpdateKey, Output: response.Output}
	}
	return operationResult{Status: response.Status, ExitCode: response.ExitCode, Output: response.Output}
}

func (c *helperClient) UpdateResult(ctx context.Context, updateKey string) updateResolution {
	response, err := c.call(ctx, helperRequest{Action: "update_result", UpdateKey: updateKey})
	if err != nil || response.UpdateState == "unavailable" {
		if err == nil {
			err = errors.New("update outcome is temporarily unavailable")
		}
		return updateResolution{Err: err}
	}
	if response.UpdateState == "pending" {
		return updateResolution{Pending: true}
	}
	if response.UpdateState != "finished" && response.UpdateState != "absent" {
		return updateResolution{Err: errors.New("helper returned an invalid update outcome")}
	}
	return updateResolution{Result: operationResult{Status: response.Status, ExitCode: response.ExitCode, Output: response.Output}}
}

func (c *helperClient) call(ctx context.Context, request helperRequest) (helperResponse, error) {
	var response helperResponse
	dialer := net.Dialer{Timeout: 2 * time.Second}
	connection, err := dialer.DialContext(ctx, "unix", c.path)
	if err != nil {
		return response, err
	}
	defer connection.Close()
	deadline, ok := ctx.Deadline()
	if !ok {
		deadline = time.Now().Add(5 * time.Second)
	}
	_ = connection.SetDeadline(deadline)
	encoder := json.NewEncoder(connection)
	if err := encoder.Encode(request); err != nil {
		return response, err
	}
	reader := io.LimitReader(connection, maxJobOutput+4096)
	decoder := json.NewDecoder(bufio.NewReader(reader))
	decoder.DisallowUnknownFields()
	if err := decoder.Decode(&response); err != nil {
		return response, err
	}
	if decoder.Decode(&struct{}{}) != io.EOF {
		return response, errors.New("helper response has trailing data")
	}
	return response, nil
}
