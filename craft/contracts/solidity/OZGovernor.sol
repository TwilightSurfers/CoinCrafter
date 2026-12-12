// SPDX-License-Identifier: MIT
pragma solidity ^0.8.20;

/**
 * @title OZGovernor
 * @dev ERC20 token with OpenZeppelin-style governance. Extends GovernanceYield
 *      with vote delegation (holders can delegate their voting power), a formal
 *      proposal lifecycle (PENDING → ACTIVE → SUCCEEDED/DEFEATED → EXECUTED),
 *      and a quorum requirement (4% of total supply).
 *
 *      governanceTax → treasuryWallet (DAO operations)
 *      yieldTax      → auto-distributed to all holders (RFI reflection)
 *
 * Constructor args (as sent by deployment-manager.js prepareConstructorArgs):
 *   name           - token name
 *   symbol         - token symbol
 *   totalSupply    - total supply in wei (18 decimals)
 *   governanceTax  - basis points (e.g. 100 = 1.0%)
 *   yieldTax       - basis points (e.g. 200 = 2.0%)
 *   treasuryWallet - address (or zero → deployer)
 *   stakingWallet  - address (or zero → deployer)
 */
contract OZGovernor {

    // ─── ERC20 metadata ──────────────────────────────────────────────────────
    string  public name;
    string  public symbol;
    uint8   public constant decimals = 18;

    // ─── Ownership ────────────────────────────────────────────────────────────
    address public owner;

    // ─── Tax config ───────────────────────────────────────────────────────────
    uint256 public governanceTax;
    uint256 public yieldTax;
    address public treasuryWallet;
    address public stakingWallet;

    // ─── RFI internals ───────────────────────────────────────────────────────
    uint256 private constant _MAX   = type(uint256).max;
    uint256 private _tTotal;
    uint256 private _rTotal;
    uint256 private _tYieldTotal;

    mapping(address => uint256) private _rOwned;
    mapping(address => uint256) private _tOwned;
    mapping(address => bool)    private _isExcluded;
    address[] private _excluded;

    mapping(address => mapping(address => uint256)) private _allowances;

    // ─── Vote Delegation ──────────────────────────────────────────────────────
    mapping(address => address)  public delegates;         // holder → delegate
    mapping(address => uint256)  public delegatedVotes;    // delegate → total votes

    // ─── Governance ───────────────────────────────────────────────────────────
    enum ProposalState { PENDING, ACTIVE, SUCCEEDED, DEFEATED, EXECUTED }

    struct Proposal {
        uint256 id;
        address proposer;
        string  description;
        uint256 votesFor;
        uint256 votesAgainst;
        uint256 startBlock;
        uint256 endBlock;       // proposer sets a voting window in blocks
        bool    executed;
        ProposalState state;
    }

    uint256 public constant VOTING_PERIOD      = 40320;  // ~1 week at 15s/block
    uint256 public constant QUORUM_NUMERATOR   = 4;      // 4% of total supply
    uint256 public constant QUORUM_DENOMINATOR = 100;

    uint256 public proposalCount;
    mapping(uint256 => Proposal) public proposals;
    mapping(uint256 => mapping(address => bool)) public hasVoted;

    // ─── Events ───────────────────────────────────────────────────────────────
    event Transfer(address indexed from, address indexed to, uint256 value);
    event Approval(address indexed owner, address indexed spender, uint256 value);
    event OwnershipTransferred(address indexed previousOwner, address indexed newOwner);
    event DelegateChanged(address indexed delegator, address indexed fromDelegate, address indexed toDelegate);
    event ProposalCreated(uint256 indexed id, address indexed proposer, string description, uint256 endBlock);
    event VoteCast(uint256 indexed proposalId, address indexed voter, bool support, uint256 weight);
    event ProposalExecuted(uint256 indexed proposalId);

    // ─── Modifiers ────────────────────────────────────────────────────────────
    modifier onlyOwner() {
        require(msg.sender == owner, "OZGovernor: caller is not the owner");
        _;
    }

    // ─── Constructor ──────────────────────────────────────────────────────────
    constructor(
        string  memory _name,
        string  memory _symbol,
        uint256 _initialSupply,
        uint256 _governanceTax,
        uint256 _yieldTax,
        address _treasuryWallet,
        address _stakingWallet
    ) {
        require(_governanceTax + _yieldTax <= 2500, "OZGovernor: total tax exceeds 25%");
        require(_initialSupply > 0, "OZGovernor: supply must be > 0");

        name           = _name;
        symbol         = _symbol;
        owner          = msg.sender;
        governanceTax  = _governanceTax;
        yieldTax       = _yieldTax;
        treasuryWallet = (_treasuryWallet != address(0)) ? _treasuryWallet : msg.sender;
        stakingWallet  = (_stakingWallet  != address(0)) ? _stakingWallet  : msg.sender;

        _tTotal = _initialSupply;
        _rTotal = (_MAX - (_MAX % _tTotal));
        _rOwned[msg.sender] = _rTotal;
        emit Transfer(address(0), msg.sender, _tTotal);
    }

    // ─── ERC20 view functions ─────────────────────────────────────────────────
    function totalSupply() public view returns (uint256) { return _tTotal; }

    function balanceOf(address account) public view returns (uint256) {
        if (_isExcluded[account]) return _tOwned[account];
        return _tokenFromReflection(_rOwned[account]);
    }

    function allowance(address _owner, address spender) public view returns (uint256) {
        return _allowances[_owner][spender];
    }

    // ─── ERC20 write functions ────────────────────────────────────────────────
    function approve(address spender, uint256 amount) public returns (bool) {
        _approve(msg.sender, spender, amount);
        return true;
    }

    function transfer(address recipient, uint256 amount) public returns (bool) {
        _transfer(msg.sender, recipient, amount);
        return true;
    }

    function transferFrom(address sender, address recipient, uint256 amount) public returns (bool) {
        _transfer(sender, recipient, amount);
        require(_allowances[sender][msg.sender] >= amount, "OZGovernor: transfer amount exceeds allowance");
        _approve(sender, msg.sender, _allowances[sender][msg.sender] - amount);
        return true;
    }

    // ─── Vote Delegation ─────────────────────────────────────────────────────
    // Delegate your voting power to another address (or self to self-delegate).
    function delegate(address delegatee) external {
        address currentDelegate = delegates[msg.sender];
        uint256 senderBalance   = balanceOf(msg.sender);

        delegates[msg.sender] = delegatee;

        if (currentDelegate != address(0) && currentDelegate != delegatee) {
            delegatedVotes[currentDelegate] -= senderBalance;
        }
        if (delegatee != address(0)) {
            delegatedVotes[delegatee] += senderBalance;
        }
        emit DelegateChanged(msg.sender, currentDelegate, delegatee);
    }

    // Returns effective voting weight: delegated power if delegated, else own balance.
    function getVotes(address account) public view returns (uint256) {
        if (delegates[account] != address(0) && delegates[account] != account) {
            return 0; // this account delegated away their votes
        }
        return balanceOf(account) + delegatedVotes[account];
    }

    // ─── Governance functions ─────────────────────────────────────────────────
    function quorum() public view returns (uint256) {
        return (_tTotal * QUORUM_NUMERATOR) / QUORUM_DENOMINATOR;
    }

    function propose(string calldata description) external returns (uint256) {
        require(getVotes(msg.sender) > 0, "OZGovernor: no voting power to propose");
        proposalCount++;
        uint256 endBlock = block.number + VOTING_PERIOD;
        proposals[proposalCount] = Proposal({
            id:           proposalCount,
            proposer:     msg.sender,
            description:  description,
            votesFor:     0,
            votesAgainst: 0,
            startBlock:   block.number,
            endBlock:     endBlock,
            executed:     false,
            state:        ProposalState.ACTIVE
        });
        emit ProposalCreated(proposalCount, msg.sender, description, endBlock);
        return proposalCount;
    }

    function castVote(uint256 proposalId, bool support) external {
        Proposal storage prop = proposals[proposalId];
        require(prop.state == ProposalState.ACTIVE, "OZGovernor: proposal not active");
        require(block.number <= prop.endBlock, "OZGovernor: voting period ended");
        require(!hasVoted[proposalId][msg.sender], "OZGovernor: already voted");

        uint256 weight = getVotes(msg.sender);
        require(weight > 0, "OZGovernor: no voting power");

        hasVoted[proposalId][msg.sender] = true;
        if (support) { prop.votesFor     += weight; }
        else          { prop.votesAgainst += weight; }
        emit VoteCast(proposalId, msg.sender, support, weight);
    }

    // Finalize a proposal after voting period ends. Anyone can call.
    function finalize(uint256 proposalId) external {
        Proposal storage prop = proposals[proposalId];
        require(prop.state == ProposalState.ACTIVE, "OZGovernor: not active");
        require(block.number > prop.endBlock, "OZGovernor: voting still open");

        uint256 totalVotes = prop.votesFor + prop.votesAgainst;
        if (totalVotes >= quorum() && prop.votesFor > prop.votesAgainst) {
            prop.state = ProposalState.SUCCEEDED;
        } else {
            prop.state = ProposalState.DEFEATED;
        }
    }

    // Owner marks a succeeded proposal as executed (after off-chain action).
    function execute(uint256 proposalId) external onlyOwner {
        Proposal storage prop = proposals[proposalId];
        require(prop.state == ProposalState.SUCCEEDED, "OZGovernor: proposal not succeeded");
        prop.state    = ProposalState.EXECUTED;
        prop.executed = true;
        emit ProposalExecuted(proposalId);
    }

    function getProposalState(uint256 proposalId) external view returns (ProposalState) {
        Proposal storage prop = proposals[proposalId];
        if (prop.state == ProposalState.ACTIVE && block.number > prop.endBlock) {
            uint256 totalVotes = prop.votesFor + prop.votesAgainst;
            if (totalVotes >= quorum() && prop.votesFor > prop.votesAgainst) {
                return ProposalState.SUCCEEDED;
            }
            return ProposalState.DEFEATED;
        }
        return prop.state;
    }

    // ─── Mint / Burn (owner only) ─────────────────────────────────────────────
    function mint(address to, uint256 tAmount) external onlyOwner {
        require(to != address(0), "OZGovernor: mint to zero address");
        uint256 rAmount = tAmount * _getRate();
        _rOwned[to] += rAmount;
        _tTotal     += tAmount;
        _rTotal     += rAmount;
        emit Transfer(address(0), to, tAmount);
    }

    function burn(address from, uint256 tAmount) external onlyOwner {
        require(balanceOf(from) >= tAmount, "OZGovernor: burn exceeds balance");
        uint256 rAmount = tAmount * _getRate();
        _rOwned[from] -= rAmount;
        _tTotal       -= tAmount;
        _rTotal       -= rAmount;
        emit Transfer(from, address(0), tAmount);
    }

    // ─── Owner admin ──────────────────────────────────────────────────────────
    function transferOwnership(address newOwner) external onlyOwner {
        require(newOwner != address(0), "OZGovernor: new owner is zero address");
        emit OwnershipTransferred(owner, newOwner);
        owner = newOwner;
    }

    function setWallets(address _treasuryWallet, address _stakingWallet) external onlyOwner {
        require(_treasuryWallet != address(0) && _stakingWallet != address(0), "OZGovernor: zero address");
        treasuryWallet = _treasuryWallet;
        stakingWallet  = _stakingWallet;
    }

    function setTaxes(uint256 _governanceTax, uint256 _yieldTax) external onlyOwner {
        require(_governanceTax + _yieldTax <= 2500, "OZGovernor: total tax exceeds 25%");
        governanceTax = _governanceTax;
        yieldTax      = _yieldTax;
    }

    function excludeFromReward(address account) external onlyOwner {
        require(!_isExcluded[account], "OZGovernor: already excluded");
        if (_rOwned[account] > 0) _tOwned[account] = _tokenFromReflection(_rOwned[account]);
        _isExcluded[account] = true;
        _excluded.push(account);
    }

    function totalYieldDistributed() external view returns (uint256) { return _tYieldTotal; }

    // ─── Internal ─────────────────────────────────────────────────────────────
    function _approve(address _owner, address spender, uint256 amount) private {
        require(_owner  != address(0), "OZGovernor: approve from zero address");
        require(spender != address(0), "OZGovernor: approve to zero address");
        _allowances[_owner][spender] = amount;
        emit Approval(_owner, spender, amount);
    }

    function _transfer(address from, address to, uint256 tAmount) private {
        require(from != address(0), "OZGovernor: transfer from zero address");
        require(to   != address(0), "OZGovernor: transfer to zero address");
        require(tAmount > 0,        "OZGovernor: amount must be > 0");
        require(balanceOf(from) >= tAmount, "OZGovernor: transfer exceeds balance");

        uint256 tGov      = (tAmount * governanceTax) / 10000;
        uint256 tYield    = (tAmount * yieldTax)      / 10000;
        uint256 tTransfer = tAmount - tGov - tYield;

        uint256 rate      = _getRate();
        uint256 rAmount   = tAmount    * rate;
        uint256 rGov      = tGov       * rate;
        uint256 rYield    = tYield     * rate;
        uint256 rTransfer = tTransfer  * rate;

        // Update delegation weights on balance change
        _updateDelegation(from, tAmount, false);
        _updateDelegation(to, tTransfer, true);

        if (_isExcluded[from]) { _tOwned[from] -= tAmount;   _rOwned[from] -= rAmount; }
        else                   { _rOwned[from] -= rAmount; }

        if (_isExcluded[to]) { _tOwned[to] += tTransfer; _rOwned[to] += rTransfer; }
        else                 { _rOwned[to] += rTransfer; }

        // Yield reflection
        if (tYield > 0) { _rTotal -= rYield; _tYieldTotal += tYield; }

        // Governance → treasury
        if (tGov > 0) {
            if (_isExcluded[treasuryWallet]) {
                _tOwned[treasuryWallet] += tGov;
                _rOwned[treasuryWallet] += rGov;
            } else {
                _rOwned[treasuryWallet] += rGov;
            }
            emit Transfer(from, treasuryWallet, tGov);
        }

        emit Transfer(from, to, tTransfer);
    }

    // Adjust delegated vote counts when balances change.
    function _updateDelegation(address account, uint256 amount, bool isCredit) private {
        address del = delegates[account];
        if (del != address(0) && del != account) {
            if (isCredit) { delegatedVotes[del] += amount; }
            else          { if (delegatedVotes[del] >= amount) delegatedVotes[del] -= amount; }
        }
    }

    function _getRate() private view returns (uint256) {
        (uint256 rSupply, uint256 tSupply) = _getCurrentSupply();
        return rSupply / tSupply;
    }

    function _getCurrentSupply() private view returns (uint256, uint256) {
        uint256 rSupply = _rTotal;
        uint256 tSupply = _tTotal;
        for (uint256 i = 0; i < _excluded.length; i++) {
            if (_rOwned[_excluded[i]] > rSupply || _tOwned[_excluded[i]] > tSupply)
                return (_rTotal, _tTotal);
            rSupply -= _rOwned[_excluded[i]];
            tSupply -= _tOwned[_excluded[i]];
        }
        if (rSupply < _rTotal / _tTotal) return (_rTotal, _tTotal);
        return (rSupply, tSupply);
    }

    function _tokenFromReflection(uint256 rAmount) private view returns (uint256) {
        require(rAmount <= _rTotal, "OZGovernor: amount > rTotal");
        return rAmount / _getRate();
    }
}
